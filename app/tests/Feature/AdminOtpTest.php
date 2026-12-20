<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\AdminOtp;
use App\Services\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 슈퍼관리자 OTP(2단계 인증) — 원본 다담다 2026-12-16 이식 */
class AdminOtpTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin', 'email' => 'boss@example.com', 'password' => 'secret-pass-1']);
    }

    private function now(string $secret, int $shift = 0): string
    {
        return Totp::code($secret, intdiv(now()->timestamp, 30) + $shift);
    }

    private function enable(): string
    {
        $secret = Totp::newSecret();
        $this->admin->forceFill(['otp_secret' => $secret, 'otp_confirmed_at' => now()])->save();

        return $secret;
    }

    private function login()
    {
        return $this->post('/login', ['email' => 'boss@example.com', 'password' => 'secret-pass-1']);
    }

    public function test_without_otp_login_works_as_before(): void
    {
        $this->login()->assertRedirect(route('admin.events.index'));
        $this->get(route('admin.settings'))->assertOk()->assertSee('관리자 OTP (2단계 인증)');
    }

    public function test_register_confirm_and_keep_current_session(): void
    {
        $this->actingAs($this->admin)->get(route('admin.otp'))->assertOk()->assertSee('등록 시작');
        $this->post(route('admin.otp.start'))->assertRedirect(route('admin.otp'));
        $secret = session('admin_otp_setup');
        $this->assertNotNull($secret);
        $this->get(route('admin.otp'))->assertSee(trim(chunk_split($secret, 4, ' ')));

        $this->post(route('admin.otp.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertFalse(AdminOtp::enabled($this->admin->fresh()));

        $this->post(route('admin.otp.confirm'), ['code' => $this->now($secret)])->assertRedirect(route('admin.otp'));
        $u = $this->admin->fresh();
        $this->assertTrue(AdminOtp::enabled($u));
        $this->assertSame($secret, $u->otp_secret);
        $this->assertNotSame($secret, \DB::table('users')->where('id', $u->id)->value('otp_secret'));   // 암호화해서 저장
        $this->get(route('admin.settings'))->assertOk();   // 지금 접속은 유지
    }

    public function test_password_then_otp_required(): void
    {
        $secret = $this->enable();
        $this->login()->assertRedirect(route('login.otp'));
        // OTP 전에는 관리 화면이 열리지 않는다
        $this->get(route('admin.settings'))->assertRedirect(route('login.otp'));
        $this->getJson(route('admin.settings'))->assertStatus(401);
        $this->get(route('login.otp'))->assertOk()->assertSee('OTP 번호 입력');

        $this->post(route('login.otp.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertSame(1, $this->admin->fresh()->otp_fail_count);

        $code = $this->now($secret);
        $this->post(route('login.otp.verify'), ['code' => $code])->assertRedirect(route('admin.settings'));   // 가려던 화면으로
        $this->get(route('admin.settings'))->assertOk();
        $this->assertSame(0, $this->admin->fresh()->otp_fail_count);

        // 같은 번호로 다시 로그인하면 거부
        $this->post('/logout');
        $this->login()->assertRedirect(route('login.otp'));
        $this->post(route('login.otp.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->get(route('admin.settings'))->assertRedirect(route('login.otp'));
    }

    public function test_session_without_otp_mark_is_blocked(): void
    {
        // 로그인 유지 쿠키 등으로 OTP 표시 없는 세션이 열려도 막힌다
        $this->enable();
        $this->actingAs($this->admin)->get(route('admin.events.index'))->assertRedirect(route('login.otp'));
        $this->get(route('admin.otp'))->assertRedirect(route('login.otp'));
    }

    public function test_five_failures_lock_ten_minutes(): void
    {
        $secret = $this->enable();
        $this->login();
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.otp.verify'), ['code' => '000000']);
        }
        $u = $this->admin->fresh();
        $this->assertTrue($u->otp_locked_until->isFuture());
        $this->post(route('login.otp.verify'), ['code' => $this->now($secret)])->assertSessionHasErrors(['code' => '여러 번 틀려 잠겼어요. 10분 뒤에 다시 해 주세요.']);
        $this->get(route('admin.settings'))->assertRedirect(route('login.otp'));

        $this->travel(11)->minutes();   // 잠금이 풀렸을 때는 OTP 입력 시간(5분)도 지났으니 비밀번호부터 다시
        $this->post(route('login.otp.verify'), ['code' => $this->now($secret)])->assertRedirect(route('login'));
        $this->login()->assertRedirect(route('login.otp'));
        $this->post(route('login.otp.verify'), ['code' => $this->now($secret)])->assertRedirect();
        $this->get(route('admin.settings'))->assertOk();
    }

    public function test_otp_input_expires_after_five_minutes(): void
    {
        $secret = $this->enable();
        $this->login();
        $this->travel(6)->minutes();
        $this->post(route('login.otp.verify'), ['code' => $this->now($secret)])->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_disable_needs_current_code_and_recovery_command(): void
    {
        $secret = $this->enable();
        $this->login();
        $this->post(route('login.otp.verify'), ['code' => $this->now($secret)]);

        $this->post(route('admin.otp.disable'), ['code' => '000000'])->assertSessionHasErrors('disable');
        $this->assertTrue(AdminOtp::enabled($this->admin->fresh()));
        $this->post(route('admin.otp.disable'), ['code' => $this->now($secret, 1)])->assertRedirect(route('admin.otp'));
        $this->assertFalse(AdminOtp::enabled($this->admin->fresh()));

        $this->enable();
        $this->artisan('admin:otp-off', ['email' => 'boss@example.com'])->assertSuccessful();
        $this->assertFalse(AdminOtp::enabled($this->admin->fresh()));
        $this->artisan('admin:otp-off', ['email' => 'nobody@example.com'])->assertFailed();
    }

    public function test_vendor_and_guest_not_affected(): void
    {
        $this->get(route('login.otp'))->assertRedirect(route('login'));
        $this->get(route('admin.otp'))->assertRedirect(route('login'));
        $vendorUser = User::factory()->create(['role' => 'gate', 'gate_name' => '정문']);
        $vendorUser->forceFill(['otp_secret' => Totp::newSecret(), 'otp_confirmed_at' => now()])->save();   // 운영사 아니면 켜져 있어도 무시
        $this->actingAs($vendorUser)->get(route('gate.scan'))->assertOk();
        $this->get(route('admin.otp'))->assertForbidden();
    }

    public function test_status_and_reset_fail_count(): void
    {
        $secret = $this->enable();
        $this->login();
        $this->post(route('login.otp.verify'), ['code' => '000000']);
        $this->post(route('login.otp.verify'), ['code' => $this->now($secret)]);
        auth()->user()->forceFill(['otp_fail_count' => 3, 'otp_locked_until' => now()->addMinutes(4)])->save();   // 시험 안에서는 로그인한 계정 객체가 이어지므로 그 객체로 바꾼다

        $this->get(route('admin.otp'))->assertOk()
            ->assertSee('마지막 OTP 인증')->assertSee(now()->format('Y-m-d'))
            ->assertSee('3회')->assertSee('잠김 — 4분 남음')->assertSee('실패 횟수 초기화');
        $this->get(route('admin.settings'))->assertSee('OTP 관리');   // 왼쪽 메뉴

        $this->post(route('admin.otp.reset-fail'))->assertRedirect(route('admin.otp'));
        $u = $this->admin->fresh();
        $this->assertSame(0, $u->otp_fail_count);
        $this->assertNull($u->otp_locked_until);
    }
}
