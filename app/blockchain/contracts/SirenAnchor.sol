// SPDX-License-Identifier: MIT
pragma solidity 0.8.24;

/**
 * SIREN 유상 포인트 원장 앵커 — 원장 묶음의 해시 하나만 순서대로 적어 둔다.
 *  - 포인트 자체는 체인에 없다(토큰이 아니다). 잔액·회원·금액·개인정보도 올라가지 않는다.
 *  - 운영사(operator) 지갑만 쓸 수 있고, 한 번 쓴 묶음 번호는 다시 쓸 수 없다(번호는 늘어나기만 한다).
 *    → 운영사도 지난 기록을 고쳐 쓸 수 없다. "그날 원장이 이 상태였다"를 누구나 대조할 수 있다.
 * 외부 라이브러리 없이 한 파일로 둔다(검토 범위를 좁히기 위해).
 */
contract SirenAnchor {
    string public constant name = "SIREN Point Ledger Anchor";

    address public operator;
    uint64 public lastBatch;
    mapping(uint64 => bytes32) public rootOf;

    event Anchored(uint64 indexed batch, bytes32 root, uint64 count);
    event OperatorChanged(address indexed previousOperator, address indexed newOperator);

    error NotOperator();
    error OutOfOrder();
    error EmptyRoot();
    error ZeroAddress();

    modifier onlyOperator() {
        if (msg.sender != operator) revert NotOperator();
        _;
    }

    constructor() {
        operator = msg.sender;
        emit OperatorChanged(address(0), msg.sender);
    }

    /// 묶음 하나를 적는다. 번호는 직전보다 커야 한다 — 같은 번호를 두 번, 지난 번호를 나중에 쓸 수 없다.
    function anchor(uint64 batch, bytes32 root, uint64 count) external onlyOperator {
        if (batch <= lastBatch) revert OutOfOrder();
        if (root == bytes32(0)) revert EmptyRoot();
        lastBatch = batch;
        rootOf[batch] = root;
        emit Anchored(batch, root, count);
    }

    function setOperator(address newOperator) external onlyOperator {
        if (newOperator == address(0)) revert ZeroAddress();
        emit OperatorChanged(operator, newOperator);
        operator = newOperator;
    }
}
