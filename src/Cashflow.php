<?php
// src/Cashflow.php
// 現金流與資產速度：收入（固定收支表＋持股配息）− 支出（消費實績＋保費＋貸款），再加上持股的預估增值。
// 所有數字都在這裡算好、換成日圓；逐月推估交給頁面上的 JavaScript（讓使用者改假設年增率時不用重新載入）。
require_once __DIR__ . '/SpendingStats.php';
require_once __DIR__ . '/YieldService.php';

class Cashflow {
    /** 算「可動用資產」時不計入的類型（房地產、動產、保單價值不容易變現） */
    public const ILLIQUID = ['RealEstate', 'Property', 'Insurance'];
    /** 支出平均用最近幾個完整月份 */
    public const SPEND_MONTHS = 3;
    /** 單筆超過這個金額（日圓）又不是房租、保費、水電、稅的交易，當作一次性大額支出 */
    public const BIG_TX = 50000;

    private ExchangeRateService $fx;
    private float $jpyUsd;

    public function __construct(ExchangeRateService $fx) {
        $this->fx = $fx;
        $this->jpyUsd = $fx->getRateToUSD('JPY');
    }

    public function toJpy(float $v, string $cur): float {
        $cur = strtoupper($cur);
        if ($cur === 'JPY' || $this->jpyUsd <= 0) return $v;
        return $v * $this->fx->getRateToUSD($cur) / $this->jpyUsd;
    }

    /** 頻率文字 → 每月倍數（每年 = 1/12）；看不懂回傳 null */
    public static function perMonth(string $freq): ?float {
        $f = preg_replace('/\s+/u', '', $freq);
        if (preg_match('/每(\d+)個?月/u', $f, $m) && (int)$m[1] > 0) return 1 / (int)$m[1];
        if (strpos($f, '每月') !== false) return 1.0;
        if (strpos($f, '每年') !== false || strpos($f, '一年') !== false) return 1 / 12;
        if (strpos($f, '每季') !== false) return 1 / 3;
        if (strpos($f, '半年') !== false || strpos($f, '學期') !== false) return 1 / 6;
        if (strpos($f, '每週') !== false) return 52 / 12;
        return null;
    }

    /**
     * @param array $accounts AssetService::getAccounts()
     * @param array $loanTerms AssetService::getLoanTerms()
     * @param array $sheet SpendingService::get()（rows, fixed, rates）
     */
    public function build(array $accounts, array $loanTerms, array $sheet, ?string $today = null): array {
        $today = $today ?? date('Y-m-d');
        $curMonth = substr($today, 0, 7);
        $warn = [];

        // ---- 資產 ----
        $assets = 0.0; $liab = 0.0; $liquid = 0.0;
        $holdings = []; $unpriced = []; $loans = [];
        $yieldItems = [];
        foreach ($accounts as $a) if (!empty($a['holding'])) $yieldItems[] = [$a['symbol'], $a['currency_unit']];
        $yields = $yieldItems ? (new YieldService())->get($yieldItems) : [];
        $assetSvc = null;

        foreach ($accounts as $a) {
            $cur = strtoupper($a['currency_unit']);
            $v = $this->toJpy((float)$a['balance'], $cur);
            if ($a['type'] === 'Liability') {
                $liab += $v;
                $t = $loanTerms[$a['name'] . '|' . $cur] ?? null;
                $bal = (float)$a['balance'];
                $interest = $t ? $bal * $t['rate'] / 100 / 12 : null;
                $payment = $t ? ($t['payment'] > 0 ? $t['payment'] : $interest) : null;
                $loans[] = [
                    'name' => $a['name'], 'cur' => $cur, 'balance' => $bal, 'balance_jpy' => $v,
                    'rate' => $t['rate'] ?? null, 'payment' => $payment, 'interest_only' => $t && $t['payment'] <= 0,
                    'interest_jpy' => $interest === null ? null : $this->toJpy($interest, $cur),
                    'payment_jpy' => $payment === null ? null : $this->toJpy($payment, $cur),
                    'has_terms' => (bool)$t,
                ];
                continue;
            }
            $assets += $v;
            if (!in_array($a['type'], self::ILLIQUID, true)) $liquid += $v;
            if (!empty($a['holding'])) {
                $y = $yields[strtoupper($a['symbol']) . '|' . $cur] ?? null;
                $divAnnual = null;
                if ($y) {
                    $assetSvc = $assetSvc ?? new AssetService();
                    $perShare = $assetSvc->convertPrice($this->fx, $y['div_ttm'], $y['currency'], $cur);
                    $divAnnual = $perShare * (float)$a['quantity'];
                }
                $holdings[] = [
                    'name' => $a['name'], 'symbol' => $a['symbol'], 'cur' => $cur, 'value_jpy' => $v,
                    'div_annual' => $divAnnual, 'div_annual_jpy' => $divAnnual === null ? null : $this->toJpy($divAnnual, $cur),
                    'div_n' => $y['div_n'] ?? null, 'yield' => $divAnnual !== null && (float)$a['balance'] > 0 ? $divAnnual / (float)$a['balance'] : null,
                    'cagr' => $y['cagr'] ?? null, 'years' => $y['years'] ?? null, 'fetched' => (bool)$y,
                ];
            } elseif (in_array($a['type'], HOLDING_TYPES, true) && $v > 0) {
                $unpriced[] = ['name' => $a['name'], 'value_jpy' => $v];
            }
        }
        $liquid -= $liab;
        usort($holdings, fn($x, $y) => $y['value_jpy'] <=> $x['value_jpy']);

        // ---- 收入（固定收支表 收支=收入）----
        $incomes = [];
        foreach ($sheet['fixed'] as $f) {
            if ($f[1] !== '收入') continue;
            $k = self::perMonth($f[4]);
            if ($k === null) { $warn[] = "「{$f[0]}」的頻率「{$f[4]}」看不懂，沒有算進去。"; continue; }
            $start = $f[9] ?? ''; $end = $f[10] ?? '';
            $incomes[] = [
                'name' => $f[0], 'sub' => $f[3], 'amount' => $f[5], 'cur' => $f[6], 'freq' => $f[4],
                'monthly_jpy' => $this->toJpy($f[5] * $k, $f[6]),
                'start' => $start, 'end' => $end,
                'estimate' => mb_strpos($f[11] ?? '', '預估') !== false,
                'active' => ($start === '' || $start <= $curMonth) && ($end === '' || $end >= $curMonth),
                'ended' => $end !== '' && $end < $curMonth,
            ];
        }
        $incomes = array_values(array_filter($incomes, fn($i) => !$i['ended']));

        // ---- 支出 ----
        $stats = new SpendingStats($sheet['rows'], [], $today, $sheet['fixed'], $sheet['rates']);
        $full = $stats->months()['full'];
        $use = array_slice($full, -self::SPEND_MONTHS);
        $byM = array_fill_keys($use, 0); $loggedIns = array_fill_keys($use, 0); $oneM = array_fill_keys($use, 0);
        // 專案：橫跨 3 個月以上的（例如育兒）是長期支出，留在日常；事件型的（旅行）算一次性
        $ongoing = [];
        foreach ($stats->projects()['list'] as $pj) if ($pj['ongoing']) $ongoing[$pj['name']] = true;
        $oneList = [];
        foreach ($sheet['rows'] as $r) {
            $m = substr($r[1], 0, 7);
            if (!isset($byM[$m])) continue;
            if ($r[5] === '壽險') { $loggedIns[$m] += $r[8]; continue; }
            $proj = $r[9] ?? '';
            $reason = null;
            if ($proj !== '' && empty($ongoing[$proj])) $reason = '專案：' . $proj;
            elseif (in_array($r[4], SpendingStats::NON_DAILY_CATS, true)) $reason = $r[4];
            elseif ($r[5] === '旅行') $reason = '旅行';
            elseif ($r[8] >= self::BIG_TX && $r[5] !== '房租' && $r[5] !== '水電瓦斯' && $r[4] !== '稅金與規費') $reason = '單筆大額';
            if ($reason) { $oneM[$m] += $r[8]; $oneList[] = ['date' => $r[1], 'store' => $r[2], 'amount_jpy' => $r[8], 'reason' => $reason]; }
            else $byM[$m] += $r[8];
        }
        usort($oneList, fn($a, $b) => $b['amount_jpy'] <=> $a['amount_jpy']);
        $living = $use ? array_sum($byM) / count($use) : null;
        $oneAvg = $use ? array_sum($oneM) / count($use) : 0;
        if (!$use) $warn[] = '記帳表還沒有完整月份，無法算每月支出。';
        $prem = $stats->premiums();
        $premMonthly = $prem['n_policies'] ? $prem['monthly_jpy'] : ($use ? array_sum($loggedIns) / count($use) : 0);

        // 貸款：網站負債帳戶有設利率才用；都沒設時，改用固定收支表裡的貸款列（當成全部是支出）
        $anyTerms = (bool)array_filter($loans, fn($l) => $l['has_terms']);
        $sheetLoan = [];
        foreach ($sheet['fixed'] as $f) {
            if ($f[1] !== '支出' || mb_strpos($f[3], '貸款') === false) continue;
            $k = self::perMonth($f[4]);
            if ($k !== null) $sheetLoan[] = ['name' => $f[0], 'monthly_jpy' => $this->toJpy($f[5] * $k, $f[6])];
        }
        $missingTerms = array_values(array_map(fn($l) => $l['name'], array_filter($loans, fn($l) => !$l['has_terms'])));
        if (!$anyTerms && $sheetLoan) $warn[] = '負債帳戶還沒設利率，暫時用固定收支表的貸款金額，而且整筆當作支出（含本金，偏保守）。';
        elseif ($missingTerms) $warn[] = '這些負債帳戶還沒設利率，沒有算利息：' . implode('、', $missingTerms) . '。';

        return [
            'month' => $curMonth,
            'twd_jpy' => $this->toJpy(1, 'TWD'),
            'net_worth_jpy' => $assets - $liab, 'liquid_jpy' => $liquid, 'assets_jpy' => $assets, 'liabilities_jpy' => $liab,
            'incomes' => $incomes,
            'holdings' => $holdings, 'unpriced' => $unpriced,
            'spend' => [
                'living_jpy' => $living, 'months' => $use, 'by_month' => $byM,
                'oneoff_avg_jpy' => $oneAvg, 'oneoff_by_month' => $oneM, 'oneoff_list' => array_slice($oneList, 0, 40), 'oneoff_n' => count($oneList),
                'big_tx' => self::BIG_TX,
                'premium_jpy' => $premMonthly, 'premium_from_sheet' => (bool)$prem['n_policies'],
            ],
            'loans' => $loans, 'use_terms' => $anyTerms, 'sheet_loans' => $anyTerms ? [] : $sheetLoan,
            'warnings' => $warn,
        ];
    }
}
