<?php
// src/GeminiService.php
// 只保留「AI 資產配置健檢」。口語記帳解析已移到 archive/line-bot-saas 分支。
require_once __DIR__ . '/../config.php';

class GeminiService {
    private string $apiKey;
    private string $model;

    public function __construct() {
        $this->apiKey = defined('GEMINI_API_KEY') ? GEMINI_API_KEY : '';
        $this->model = defined('GEMINI_MODEL') ? GEMINI_MODEL : 'gemini-2.5-flash';
    }

    public function isConfigured(): bool {
        return $this->apiKey !== '';
    }

    /** 沒設定好時回傳原因（給畫面顯示），設定好了回傳 null */
    public function configProblem(): ?string {
        if ($this->apiKey !== '') return null;
        return defined('GEMINI_API_KEY')
            ? '.env 裡有 GEMINI_API_KEY 這一行，但等號後面是空的，請把金鑰貼在等號後面。'
            : '.env 裡找不到 GEMINI_API_KEY 這一行，請新增 GEMINI_API_KEY=你的金鑰。';
    }

    /**
     * 依「程式算好的」變動明細，用白話說明淨值為什麼上升或下降。
     * $typeNames: 類型代碼 => 中文名稱；$label: 例如「近 6 個月」
     */
    public function analyzeChange(array $b, string $label, array $typeNames): string {
        $n = fn($x) => ($x < 0 ? '-' : '') . number_format(abs($x));
        $sg = fn($x) => ($x >= 0 ? '+' : '-') . number_format(abs($x));
        $lines = [];
        foreach ($b['by_type'] as $t => $v) {
            if (abs($v['delta']) < 1 && abs($v['start']) < 1) continue;
            $lines[] = '- ' . ($typeNames[$t] ?? $t) . ': ' . $n($v['start']) . ' -> ' . $n($v['end']) . '（' . $sg($v['delta']) . '）';
        }
        $mov = [];
        foreach ($b['movers'] as $m) {
            $mov[] = '- ' . $m['name'] . '（' . ($typeNames[$m['type']] ?? $m['type']) . ($m['holding'] ? '，以股數記錄' : '') . '）: '
                   . $n($m['start']) . ' -> ' . $n($m['end']) . '（' . $sg($m['delta']) . '）' . ($m['is_new'] ? '，期間內新增的帳戶' : '');
        }
        $short = $b['shortened'] ? "（注意：歷史資料從 {$b['first_date']} 才開始，所以實際比較區間比「{$label}」短）" : '';
        $prompt = "以下是個人資產在「{$label}」的變動（單位：新台幣，期間 {$b['start_date']} 到 {$b['end_date']}）{$short}。\n"
            . "淨值: " . $n($b['net_start']) . ' -> ' . $n($b['net_end']) . '（' . $sg($b['net_change']) . "）\n\n"
            . "各類型變動（負債以負數表示，所以負債減少會讓淨值上升）:\n" . implode("\n", $lines) . "\n\n"
            . "變動最大的帳戶:\n" . ($mov ? implode("\n", $mov) : '- 無') . "\n\n"
            . "請用繁體中文、條列式，300 字以內，說明淨值上升或下降主要是哪些項目造成的，依影響大小排序。\n"
            . "規則：只能使用上面給的數字，不要自己再計算或推測沒有給的數字；不要加表情符號；不要給買賣或投資建議。\n"
            . "說明限制：以股數記錄的股票，市值變動可能來自股價漲跌，也可能是買賣股數，這份資料分不出來，請用「市值變動」這種說法；"
            . "匯率本身的變動沒有計入（起點和現在都用現在的匯率換算）。\n"
            . "最後加上：（以上為 AI 整理，僅供參考，非投資建議。）";
        return $this->generate($prompt);
    }

    /**
     * 依資產負債數據產生健檢文字
     */
    public function analyzePortfolio(array $assetData): string {
        $charts = $assetData['charts'] ?? [];

        $netWorth = number_format($assetData['global_twd_net_worth'] ?? 0);
        $totalAssets = number_format($charts['total_assets'] ?? 0);
        $totalLiabilities = number_format($charts['total_liabilities'] ?? 0);
        $cash = number_format($charts['cash'] ?? 0);
        $invest = number_format($charts['investment'] ?? 0);
        $stock = number_format($charts['stock'] ?? 0);
        $bond = number_format($charts['bond'] ?? 0);
        $crypto = number_format($charts['crypto'] ?? 0);

        $prompt = <<<EOD
請根據以下個人資產負債數據（單位：新台幣），做一份 300 字以內的資產結構整理：

- 總資產: {$totalAssets}
- 總負債: {$totalLiabilities}
- 淨值: {$netWorth}
- 現金部位: {$cash}
- 投資部位: {$invest}（股票 {$stock}、債券 {$bond}、加密貨幣 {$crypto}）

請用繁體中文、條列式說明：
1. 各部位占比
2. 現金是否足夠覆蓋短期支出、負債比高低
3. 值得留意的集中風險
不要加表情符號。最後加上：（以上為 AI 整理，僅供參考，非投資建議。）
EOD;

        return $this->generate($prompt);
    }

    /**
     * 多輪問答。$system 是背景資料與規則；$turns 是 [['role' => 'user'|'model', 'text' => '...'], ...]，最後一筆是使用者的新問題。
     */
    public function chat(string $system, array $turns): string {
        $contents = [];
        foreach ($turns as $t) {
            $contents[] = ['role' => $t['role'] === 'model' ? 'model' : 'user', 'parts' => [['text' => (string)$t['text']]]];
        }
        return $this->request([
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => $contents,
        ]);
    }

    protected function generate(string $prompt): string {
        return $this->request(['contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]]]);
    }

    protected function request(array $payload): string {

        $ch = curl_init((getenv('GEMINI_API_BASE') ?: 'https://generativelanguage.googleapis.com') . "/v1beta/models/{$this->model}:generateContent");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $this->apiKey],
        ]);
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // 把真正的失敗原因顯示出來（不含金鑰），才知道要改哪裡
        if ($response === false) {
            error_log("GeminiService: cannot reach Google: {$curlError}");
            return "AI 呼叫失敗：主機連不到 Google（{$curlError}）。可能是主機擋了對外連線，請問主機商。";
        }
        $result = json_decode((string)$response, true);
        if ($status !== 200 || !is_array($result)) {
            $msg = is_array($result) ? (string)($result['error']['message'] ?? '') : '';
            error_log("GeminiService: HTTP {$status} model={$this->model}: {$msg}");
            $hint = '';
            if ($status === 400 && stripos($msg, 'API key') !== false) $hint = ' → 金鑰不正確或已被撤銷，請到 Google AI Studio 重新建立一把。';
            elseif ($status === 403) $hint = ' → 金鑰沒有權限，或這把金鑰有限制使用的網站／IP。';
            elseif ($status === 404) $hint = ' → 模型「' . $this->model . '」不存在或已停用，可在 .env 加 GEMINI_MODEL=新的模型名稱。';
            elseif ($status === 429) $hint = ' → 用量超過額度，稍後再試。';
            return "AI 呼叫失敗（HTTP {$status}）：" . ($msg !== '' ? mb_substr($msg, 0, 200) : '沒有說明') . $hint;
        }
        $text = $result['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if ($text === null) {
            $reason = (string)($result['candidates'][0]['finishReason'] ?? $result['promptFeedback']['blockReason'] ?? '未知');
            error_log("GeminiService: empty response, reason {$reason}");
            return "AI 沒有回傳內容（原因：{$reason}），請再按一次。";
        }
        return $text;
    }
}
