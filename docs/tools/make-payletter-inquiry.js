// 페이레터 문의서(워드) 생성기. 내용이 바뀌면 아래 CONTENT 만 고치고 다시 돌린다.
//   NODE_PATH=<docx 가 설치된 node_modules> node docs/tools/make-payletter-inquiry.js
const fs = require('fs');
const path = require('path');
const { Document, Packer, Paragraph, TextRun, Table, TableRow, TableCell, WidthType, ShadingType, BorderStyle, AlignmentType, LevelFormat, Footer, PageNumber } = require('docx');

const CONTENT = {
  version: 'v3',
  date: '2026-12-26',
  title: '선불 포인트 충전 결제 서비스 적용 가능 여부 및 조건 문의',
  subject: '[선불 포인트 충전] 결제 서비스 적용 가능 여부 및 조건 문의 ([회사명] / 가맹점 ID [      ])',
  intro: [
    '안녕하세요. [회사명] [담당자명]입니다.',
    '당사는 공연 티켓 예매와 공연장 내 입점 매장 주문 서비스를 운영하고 있으며, 현재 귀사 가맹점(가맹점 ID: [      ])으로 결제 서비스를 이용하고 있습니다.',
    '신규 기능으로 "회원이 신용카드로 포인트를 충전하고, 그 포인트로 사이트 안에서 상품을 결제하는 서비스"를 준비하고 있어, 적용 가능 여부와 조건을 문의드립니다.',
  ],
  overview: [
    ['내용', '회원이 카드로 포인트를 충전(1포인트 = 1원)하고, 사이트 내 입점 매장 상품(음식·굿즈) 주문과 공연 티켓 예매 결제에 사용합니다. 결제 금액의 일부만 포인트로 내고 나머지를 카드로 결제할 수도 있습니다.'],
    ['사용처', '당사 사이트 안에서만 사용합니다. 회원 간 양도, 현금화, 외부 사용은 없습니다.'],
    ['법적 성격', '입점 매장(제3자)에서 사용되므로 전자금융거래법상 선불전자지급수단에 해당하는 것으로 보고 있으며, 발행잔액 30억 원 미만·연간 총발행액 500억 원 미만의 등록 면제 범위에서 운영할 계획입니다. 한도는 시스템에서 상시 집계하고, 근접 시 신규 충전을 자동으로 제한합니다.'],
    ['충전 단위(안)', '1만 / 3만 / 5만 / 10만 원, 회원 1인 보유 한도 50만 원, 유효기간은 충전일부터 5년'],
    ['환급', '남은 포인트는 회원이 신청하면 환급합니다. 충전일부터 7일 이내이거나 충전 건의 60%(1만 원 이하 충전 건은 80%) 이상을 사용한 경우는 수수료 없이 전액, 그 밖에는 환급액의 10%(5만 원 초과 충전 건은 5%)를 빼고 환급합니다. 회사 사정으로 쓸 수 없게 된 경우는 전액 환급합니다. 현재는 회원 본인 명의 계좌로 3영업일 이내 입금하는 방식으로 준비했으며, 카드 취소로 처리할 수 있는 범위는 아래 6번으로 문의드립니다.'],
    ['준비 상태', '포인트 원장, 포인트 결제(매장 주문·티켓), 주문·예매 취소 시 포인트 복구, 환급 신청·처리, 포인트 이용약관은 개발을 마쳤고, 카드 충전(귀사 결제 연동)만 남아 있습니다.'],
    ['예상 규모', '월 충전액 약 [      ]원, 건당 평균 [      ]원 (서비스 개시 예정: [      ])'],
  ],
  questions: [
    ['가능 여부', '위와 같은 선불 포인트 충전 결제를 귀사 서비스로 받을 수 있습니까? 기존 가맹점 ID로 가능한지, 별도 가맹점 ID·별도 계약이 필요한지 알려 주십시오.'],
    ['업종·심사', '적용되는 업종 분류와 카드사 심사 절차, 필요 서류, 소요 기간을 알려 주십시오. 심사가 어려운 카드사가 있다면 함께 알려 주십시오.'],
    ['수수료·정산', '포인트 충전 건에 적용되는 수수료율과 정산 주기를 알려 주십시오. 보증보험 가입이나 정산 한도 조건이 있는지도 부탁드립니다.'],
    ['결제수단', '신용카드 외에 사용할 수 있는 결제수단과, 포인트 충전에 제한되는 결제수단이 있는지 알려 주십시오.'],
    ['한도', '개인 신용카드의 선불전자지급수단 구매 월 100만 원 한도가 귀사 또는 카드사 측에서 자동 적용되는지, 가맹점이 별도로 관리해야 하는지 알려 주십시오.'],
    ['취소·부분취소', '충전 건의 전체 취소와 부분취소가 가능한지, 가능한 결제수단과 취소 가능 기간을 알려 주십시오. 구체적으로 ① 충전 후 쓰지 않은 건의 전체 취소 ② 일부를 쓴 뒤 남은 금액만큼의 부분취소 ③ 환급 수수료를 뺀 금액만큼의 부분취소가 각각 가능한지 부탁드립니다. 취소 가능 기간이 지났거나 부분취소가 안 되는 건을 당사가 회원 계좌로 직접 입금해 환급해도 되는지, 이때 귀사·카드사 측 제한이나 필요한 절차가 있는지도 안내 부탁드립니다.'],
    ['과세 구분', '포인트 충전 건을 비과세(면세) 금액으로 요청해야 하는지, 전표상 과세 구분을 어떻게 설정해야 하는지 알려 주십시오.'],
    ['현금영수증', '충전 시점과 포인트 사용 시점의 현금영수증 발급 처리 기준이 있다면 알려 주십시오.'],
    ['연동 규격', '다음 항목의 최신 규격서를 요청드립니다: 결제 요청, 결제 결과 통지(콜백), 결제 상태 조회, 취소·부분취소 API / 결과 통지의 위변조 검증 방법(해시 구성 항목)과 재전송 규칙 / 결과 통지를 보내는 귀사 서버의 IP 대역.'],
    ['시험 환경', '개발·시험용 가맹점 ID와 키, 시험 결제 방법을 요청드립니다.'],
    ['차지백·부정결제', '포인트 충전 건에서 카드 분쟁이 발생했을 때의 처리 절차와 가맹점 부담 기준을 알려 주십시오.'],
  ],
  closing: ['검토에 필요한 추가 자료가 있으면 말씀해 주십시오. 회신 부탁드립니다.', '감사합니다.'],
  sign: [['회사명', '[      ]'], ['담당자', '[      ]'], ['연락처 / 이메일', '[      ] / [      ]'], ['사업자등록번호', '[      ]'], ['사이트', '[      ]']],
  // 보내기 전에 지우는 내부 메모 (별도 쪽)
  internal: [
    '[      ] 로 표시한 곳은 직접 채웁니다: 회사명, 담당자, 가맹점 ID, 예상 규모, 개시 예정일, 연락처.',
    '"현재 귀사 가맹점으로 이용 중" 문장은 이 법인 명의로 페이레터 계약이 있을 때만 둡니다. 없으면 "신규 가맹 문의"로 바꿉니다.',
    '충전 단위와 보유 한도(1만~10만 원, 50만 원)는 추천안입니다. 다르게 정하면 고칩니다.',
    '환급 수수료 규칙은 사이트에 실제로 들어가 있는 값입니다(설정 파일의 points.refund, 포인트 이용약관 제6조와 같은 값). 근거로 삼은 것은 전자상거래법 제17조(7일), 공정위 신유형 상품권 표준약관(60%·80% 사용 시 잔액 반환, 90%·95% 반환 비율), 전자금융거래법 제19조 제2항입니다. 이 포인트에 표준약관이 그대로 적용된다는 공정위 해석은 찾지 못했고, 90%·95%는 원문상 유효기간이 지난 뒤의 비율을 빌려 쓴 것입니다. 규칙을 바꾸면 사이트 설정과 이 문의서를 함께 고칩니다.',
    '환급은 지금 계좌 입금(운영사가 직접 이체 후 완료 처리)으로만 만들어져 있습니다. 6번 회신에서 카드 취소가 가능하다고 하면 카드 취소 연동을 추가로 개발합니다.',
    '"준비 상태" 줄은 상대가 궁금해하지 않을 내용이면 지워도 됩니다. 포인트 기능은 두 서버 모두 꺼진 상태(SIREN_POINTS=false)로 올라가 있습니다.',
    '블록체인 기록(원장 해시를 체인에 올리는 것)은 결제 흐름과 무관해 문의서에 넣지 않았습니다. 상대가 물으면 사실대로 설명합니다.',
    '법령 수치(30억·500억 원)는 2026-12-17 시행 전자금융거래법 시행령 제15조 제5항 기준입니다. 산정방법은 전자금융감독규정 제42조(발행잔액 = 분기 말 미상환 잔액 평균, 연간 총발행액 = 직전 사업연도 발행 총액)이고, 무상분·취소분 처리는 규정에 없습니다.',
    '등록 면제 사업자에게 충전금 별도관리·환급·발행한도를 직접 지우는 조문은 찾지 못했습니다(조문 해석이며 금융위 유권해석은 미확인). 문의서의 "미사용 잔액은 환급"은 법정 의무와 무관하게 우리가 지키려는 운영 원칙입니다.',
    '5번 문의의 "월 100만 원 한도"는 카드업계 기준으로 알고 있는 수치이며 원문을 확인하지 못했습니다. 그래서 단정하지 않고 질문 형태로 두었습니다.',
  ],
  history: [['v1', '2026-12-25', '최초 작성'], ['v2', '2026-12-26', '본문 변경 없음. 내부 메모에 법령 원문 대조 결과 반영(산정방법 조문, 면제 사업자 의무 범위, 월 100만 원 한도는 미확인 표시). 문의 표의 번호 칸 너비 조정.'], ['v3', '2026-12-26', '개요: 사용처에 공연 티켓 결제와 포인트·카드 나눠 내기 추가, 유효기간 5년 추가, 환불 줄을 실제 환급 규칙(수수료·입금 기한·계좌 입금 방식)으로 교체, 준비 상태 줄 추가. 문의 6번: 전체 취소·부분취소 세 가지 경우와 계좌 직접 환급 가능 여부로 구체화. 내부 메모: 환급 규칙의 근거와 미확인 사항, 계좌 입금 방식 설명 추가.']],
};

const FONT = '맑은 고딕';
const run = (text, o = {}) => new TextRun({ text, font: FONT, size: 21, ...o });
const p = (text, o = {}) => new Paragraph({ spacing: { after: 120, line: 320 }, ...o.para, children: [run(text, o.run)] });
const h = (text) => new Paragraph({ spacing: { before: 280, after: 140 }, keepNext: true, children: [run(text, { bold: true, size: 24 })] });
const line = { style: BorderStyle.SINGLE, size: 4, color: 'BFBFBF' };
const borders = { top: line, bottom: line, left: line, right: line };
const cell = (text, w, head = false) => new TableCell({
  width: { size: w, type: WidthType.DXA }, borders, margins: { top: 90, bottom: 90, left: 120, right: 120 },
  shading: head ? { type: ShadingType.CLEAR, fill: 'F2F2F2', color: 'auto' } : undefined,
  children: [new Paragraph({ spacing: { line: 300 }, children: [run(text, { bold: head, size: 20 })] })],
});
const table = (rows, widths, header) => new Table({
  width: { size: widths.reduce((a, b) => a + b, 0), type: WidthType.DXA }, columnWidths: widths,
  rows: [...(header ? [new TableRow({ tableHeader: true, children: header.map((t, i) => cell(t, widths[i], true)) })] : []),
    ...rows.map((r) => new TableRow({ cantSplit: true, children: r.map((t, i) => cell(t, widths[i], !header && i === 0)) }))],
});
const C = CONTENT;
const W = 9026; // A4, 여백 1인치

const doc = new Document({
  creator: 'SIREN Ticket', title: C.title,
  numbering: { config: [{ reference: 'memo', levels: [{ level: 0, format: LevelFormat.BULLET, text: '•', alignment: AlignmentType.LEFT, style: { paragraph: { indent: { left: 420, hanging: 260 } } } }] }] },
  sections: [{
    properties: { page: { margin: { top: 1440, bottom: 1440, left: 1440, right: 1440 } } },
    footers: { default: new Footer({ children: [new Paragraph({ alignment: AlignmentType.CENTER, children: [run(`${C.version} · ${C.date} · `, { size: 16, color: '808080' }), new TextRun({ children: [PageNumber.CURRENT], font: FONT, size: 16, color: '808080' })] })] }) },
    children: [
      new Paragraph({ spacing: { after: 80 }, children: [run(C.title, { bold: true, size: 32 })] }),
      new Paragraph({ spacing: { after: 240 }, border: { bottom: { style: BorderStyle.SINGLE, size: 8, color: '000000', space: 6 } }, children: [run(`수신: 페이레터 가맹점 담당자 귀하   ·   작성일: ${C.date}`, { size: 18, color: '595959' })] }),
      p(`제목: ${C.subject}`, { run: { bold: true } }),
      ...C.intro.map((t) => p(t)),
      h('1. 서비스 개요'),
      table(C.overview, [1900, W - 1900]),
      h('2. 문의 사항'),
      table(C.questions.map((q, i) => [String(i + 1), q[0], q[1]]), [800, 1700, W - 2500], ['번호', '항목', '문의 내용']),
      new Paragraph({ spacing: { before: 240 }, children: [] }),
      ...C.closing.map((t) => p(t)),
      new Paragraph({ spacing: { before: 120 }, children: [] }),
      table(C.sign, [2300, W - 2300]),

      new Paragraph({ pageBreakBefore: true, spacing: { after: 80 }, children: [run('내부 메모 — 보내기 전에 이 쪽은 지웁니다', { bold: true, size: 26, color: 'C00000' })] }),
      h('보내기 전 확인'),
      ...C.internal.map((t) => new Paragraph({ numbering: { reference: 'memo', level: 0 }, spacing: { after: 100, line: 320 }, children: [run(t)] })),
      h('바뀐 내용'),
      table(C.history, [1100, 1700, W - 2800], ['판', '날짜', '내용']),
    ],
  }],
});

const out = path.join(__dirname, '..', '페이레터_선불포인트_충전_문의서.docx');
Packer.toBuffer(doc).then((buf) => { fs.writeFileSync(out, buf); console.log('saved', out, buf.length); });
