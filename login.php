<?php
require_once __DIR__ . '/src/bootstrap.php';

$auth = new AuthService();
if ($auth->userId()) redirect('index.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($auth->checkPassword((string)($_POST['password'] ?? ''))) {
        $auth->login();
        redirect('index.php');
    }
    sleep(1); // 減緩暴力嘗試
    $error = '密碼錯誤';
}

page_header('登入｜資產管理', false); ?>
    <div class="login-wrap">
      <form class="card login-card" method="post">
        <h1>資產管理</h1>
        <p class="muted">請輸入密碼</p>
        <input type="password" name="password" class="input" placeholder="密碼" autocomplete="current-password" required autofocus>
        <?php if ($error): ?><p class="error-text"><?= h($error) ?></p><?php endif; ?>
        <button class="btn btn-primary btn-block">登入</button>
      </form>
    </div>
<?php page_footer();
