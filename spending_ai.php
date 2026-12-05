<?php
// spending_ai.php — 消費總覽的 AI 問答與「更新記帳表資料」（回傳 JSON）
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/SpendingService.php';
require_once __DIR__ . '/src/SpendingStats.php';
require_once __DIR__ . '/src/GeminiService.php';

header('Content-Type: application/json; charset=utf-8');
$out = function (array $a, int $code = 200) { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; };

if (!(new AuthService())->userId()) $out(['ok' => false, 'error' => '登入已過期，請重新整理頁面。'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['ok' => false, 'error' => 'POST only'], 405);
if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) $out(['ok' => false, 'error' => '表單已過期，請重新整理頁面。'], 400);

$action = (string)($_POST['action'] ?? '');
$svc = new SpendingService();

if ($action === 'refresh') {
    if (!$svc->isConfigured()) $out(['ok' => false, 'error' => '尚未設定記帳表連線。']);
    $err = $svc->refresh();
    $out($err ? ['ok' => false, 'error' => $err] : ['ok' => true]);
}

if ($action === 'clear') {
    unset($_SESSION['spend_chat']);
    $out(['ok' => true]);
}

if ($action === 'ask') {
    $q = trim((string)($_POST['q'] ?? ''));
    if ($q === '') $out(['ok' => false, 'error' => '請輸入問題。']);
    $q = mb_substr($q, 0, 1000);
    $gemini = new GeminiService();
    if (!$gemini->isConfigured()) $out(['ok' => false, 'error' => $gemini->configProblem()]);
    if (!$svc->isConfigured()) $out(['ok' => false, 'error' => '尚未設定記帳表連線。']);

    $data = $svc->get();
    $stats = new SpendingStats($data['rows'], $data['items'], null, $data['fixed'], $data['rates']);
    $age = $data['age'];
    $system = "你是這個家庭的記帳助理，根據下面的消費資料回答問題。\n"
        . "規則：\n"
        . "1. 只能用下面給的數字；需要的數字資料裡沒有，就直接說資料裡沒有，不要編造或自行估計。\n"
        . "2. 用繁體中文回答，簡潔、條列，通常 250 字以內；金額用日圓並加千分位。\n"
        . "3. 可以指出花費偏高、變動大的地方，也可以提出一般性的節省方向；不要給投資、保險商品或稅務建議。\n"
        . "4. 資料只有幾個月，談趨勢時要提醒樣本少。當月還沒結束，不要拿當月和完整月份直接比較總額。\n"
        . "5. 你不能修改記帳表；使用者要新增或修改資料時，請他在記帳表修改後按「更新記帳表資料」。\n"
        . "資料最後更新：" . ($age === null ? '未知' : ($age < 3600 ? floor($age / 60) . ' 分鐘前' : floor($age / 3600) . ' 小時前')) . "。\n\n"
        . $stats->aiContext();

    $hist = $_SESSION['spend_chat'] ?? [];
    $turns = array_merge($hist, [['role' => 'user', 'text' => $q]]);
    session_write_close();                                   // AI 回答要幾秒，先放開 session，其他頁面才不會卡住
    $answer = $gemini->chat($system, $turns);
    session_start();
    $failed = strpos($answer, 'AI 呼叫失敗') === 0 || strpos($answer, 'AI 沒有回傳內容') === 0;
    if (!$failed) {
        $turns[] = ['role' => 'model', 'text' => $answer];
        $_SESSION['spend_chat'] = array_slice($turns, -12);   // 保留最近 6 問 6 答
    }
    $out(['ok' => !$failed, 'answer' => $failed ? null : $answer, 'error' => $failed ? $answer : null]);
}

$out(['ok' => false, 'error' => 'unknown action'], 400);
