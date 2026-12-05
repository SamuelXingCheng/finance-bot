<?php
// src/bootstrap.php — 每個頁面共用的載入與小工具
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/AssetService.php';

AuthService::startSession();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

const ACCOUNT_TYPES = [
    'Cash' => '現金及存款',
    'Stock' => '股票',
    'Bond' => '債券',
    'Crypto' => '加密貨幣',
    'RealEstate' => '房地產',
    'Property' => '其他資產',
    'Insurance' => '保險',
    'Investment' => '其他投資',
    'Liability' => '負債',
];
const CURRENCIES = [
    'TWD' => '新台幣 TWD', 'JPY' => '日圓 JPY', 'USD' => '美元 USD', 'EUR' => '歐元 EUR', 'CNY' => '人民幣 CNY',
    'BTC' => '比特幣 BTC', 'ETH' => '以太幣 ETH', 'USDT' => 'USDT', 'USDC' => 'USDC', 'SOL' => 'SOL', 'ADA' => 'ADA',
];
const STALE_DAYS = 30;
const CHANGE_LABELS = ['1m' => '近 1 個月', '6m' => '近 6 個月', '1y' => '近 1 年'];
// 可以用「代號＋股數」記錄的類型
const HOLDING_TYPES = ['Stock', 'Bond', 'Investment'];

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function twd($n): string { return 'NT$ ' . number_format(round((float)$n)); }

function amount($n, string $cur): string {
    $n = (float)$n;
    if (in_array($cur, ['TWD', 'JPY', 'KRW'], true)) return number_format($n);
    if (in_array($cur, ExchangeRateService::FIAT_CURRENCIES, true)) return number_format($n, 2);
    return rtrim(rtrim(number_format($n, 8, '.', ','), '0'), '.');
}

function days_since(?string $dt): ?int {
    if (!$dt) return null;
    $t = strtotime($dt);
    return $t ? (int)floor((time() - $t) / 86400) : null;
}

function require_login(): int {
    $uid = (new AuthService())->userId();
    if (!$uid) { header('Location: login.php'); exit; }
    return $uid;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }

function check_csrf(): void {
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('表單已過期，請重新整理頁面再試一次。');
    }
}

function flash(?string $msg = null, string $type = 'ok'): ?array {
    if ($msg !== null) { $_SESSION['flash'] = ['msg' => $msg, 'type' => $type]; return null; }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $url): void { header('Location: ' . $url); exit; }

function page_header(string $title, bool $nav = true): void {
    $f = flash(); ?>
<!doctype html>
<html lang="zh-Hant">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="dark">
  <meta name="theme-color" content="#121212">
  <title><?= h($title) ?></title>
  <link rel="icon" href="assets/favicon.ico">
  <link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
  <link rel="manifest" href="assets/site.webmanifest">
  <link rel="stylesheet" href="assets/style.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/style.css') ?>">
</head>
<body>
<?php if ($nav): ?>
  <header class="topbar">
    <a class="brand" href="index.php">資產管理</a>
    <nav class="topnav">
      <?php $cur = basename($_SERVER['SCRIPT_NAME'] ?? ''); ?>
      <a href="index.php" class="<?= $cur === 'index.php' ? 'active' : '' ?>">資產</a>
      <a href="spending_overview.php" class="<?= in_array($cur, ['spending.php', 'spending_overview.php'], true) ? 'active' : '' ?>">消費</a>
      <a href="cashflow.php" class="<?= $cur === 'cashflow.php' ? 'active' : '' ?>">現金流</a>
    </nav>
    <form method="post" action="logout.php"><?= csrf_field() ?><button class="btn btn-ghost btn-sm">登出</button></form>
  </header>
<?php endif; ?>
  <main class="main">
<?php if ($f): ?>
    <div class="flash <?= h($f['type']) ?>"><?= h($f['msg']) ?></div>
<?php endif;
}

function page_footer(): void { ?>
  </main>
</body>
</html>
<?php }
