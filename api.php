<?php
// api.php — 個人資產管理 API（單一使用者）
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/AuthService.php';
require_once __DIR__ . '/src/AssetService.php';
require_once __DIR__ . '/src/GeminiService.php';

// CORS：只允許 .env 的 APP_ORIGIN；同網域部署時不需要
if (APP_ORIGIN !== '') {
    header('Access-Control-Allow-Origin: ' . APP_ORIGIN);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function respond(array $body, int $code = 200): void {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function jsonInput(): array {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function requirePost(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(['status' => 'error', 'message' => 'Method not allowed'], 405);
    }
}

try {
    $action = $_GET['action'] ?? '';
    $auth = new AuthService();

    // ---- 登入（不需 token）----
    if ($action === 'login') {
        requirePost();
        $input = jsonInput();
        if (!$auth->checkPassword((string)($input['password'] ?? ''))) {
            sleep(1); // 減緩暴力嘗試
            respond(['status' => 'error', 'message' => '密碼錯誤'], 401);
        }
        respond(['status' => 'success', 'data' => ['token' => $auth->issueToken()]]);
    }

    // ---- 其餘 API 都需要 token ----
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $userId = null;
    if (preg_match('/Bearer\s(\S+)/', $authHeader, $m)) {
        $userId = $auth->verifyToken($m[1]);
    }
    if (!$userId) {
        respond(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $assetService = new AssetService();

    switch ($action) {

        case 'asset_summary':
            respond(['status' => 'success', 'data' => $assetService->getNetWorthSummary($userId)]);

        case 'get_accounts':
            respond(['status' => 'success', 'data' => $assetService->getAccounts($userId)]);

        case 'save_account':
            requirePost();
            $input = jsonInput();
            $name = trim($input['name'] ?? '');
            if ($name === '') {
                respond(['status' => 'error', 'message' => '帳戶名稱不能為空'], 400);
            }
            $ok = $assetService->upsertAccountBalance(
                $userId,
                $name,
                (float)($input['balance'] ?? 0),
                $input['type'] ?? 'Cash',
                $input['currency'] ?? 'TWD',
                $input['date'] ?? date('Y-m-d')
            );
            respond($ok
                ? ['status' => 'success', 'message' => '帳戶快照已儲存']
                : ['status' => 'error', 'message' => '儲存失敗']);

        case 'delete_account':
            requirePost();
            $name = jsonInput()['name'] ?? '';
            if ($name === '') {
                respond(['status' => 'error', 'message' => '缺少帳戶名稱'], 400);
            }
            respond($assetService->deleteAccount($userId, $name)
                ? ['status' => 'success', 'message' => "帳戶 [{$name}] 已刪除"]
                : ['status' => 'error', 'message' => '刪除失敗']);

        case 'asset_history':
            $range = $_GET['range'] ?? '1y';
            respond(['status' => 'success', 'data' => $assetService->getAssetHistory($userId, $range)]);

        case 'get_account_history':
            $accountName = $_GET['name'] ?? '';
            if ($accountName === '') {
                respond(['status' => 'error', 'message' => '缺少帳戶名稱'], 400);
            }
            respond(['status' => 'success', 'data' => $assetService->getAccountSnapshots($userId, $accountName)]);

        case 'delete_snapshot':
            requirePost();
            $input = jsonInput();
            $accountName = $input['account_name'] ?? '';
            $snapshotDate = $input['snapshot_date'] ?? '';
            if ($accountName === '' || $snapshotDate === '') {
                respond(['status' => 'error', 'message' => '缺少帳戶名稱或快照日期'], 400);
            }
            respond($assetService->deleteSnapshot($userId, $accountName, $snapshotDate)
                ? ['status' => 'success', 'message' => '歷史快照已刪除']
                : ['status' => 'error', 'message' => '刪除失敗']);

        case 'analyze_portfolio':
            $gemini = new GeminiService();
            if (!$gemini->isConfigured()) {
                respond(['status' => 'error', 'message' => '尚未設定 GEMINI_API_KEY']);
            }
            $text = $gemini->analyzePortfolio($assetService->getNetWorthSummary($userId));
            respond(['status' => 'success', 'data' => $text]);

        default:
            respond(['status' => 'error', 'message' => 'Invalid action.'], 400);
    }

} catch (Throwable $e) {
    error_log('API Error: ' . $e->getMessage());
    respond(['status' => 'error', 'message' => 'Server error occurred.'], 500);
}
