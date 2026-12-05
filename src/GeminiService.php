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

        $payload = [
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]]
        ];

        $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $this->apiKey],
        ]);
        $response = curl_exec($ch);
        curl_close($ch);

        $result = json_decode((string)$response, true);
        return $result['candidates'][0]['content']['parts'][0]['text'] ?? 'AI 目前無法進行分析，請稍後再試。';
    }
}
