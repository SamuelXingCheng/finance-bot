<?php
// src/SpendingStats.php
// 消費總覽用的統計：逐月加總、平均／中位數／標準差、和日本家計調查比較、給 AI 的資料摘要。
// 數字都在這裡用程式算，AI 只拿算好的結果來說明。

class SpendingStats {
    // 「只看日常開銷」時排除的分類／子分類（和 spending.php 相同）
    public const NON_DAILY_CATS = ['返台相關'];
    public const NON_DAILY_SUBS = ['房租', '旅行', '壽險'];

    // 總務省「家計調査」家計収支編 二人以上の世帯・世帯人員 4 人，2025 年平均（每月，日圓）
    // e-Stat 表 0002070009。這是平均數；家計調查沒有公布各費目的中位數。
    public const SURVEY_YEAR = 2025;
    public const SURVEY = [
        '食料' => 103384, '住居' => 17245, '光熱・水道' => 25942, '家具・家事用品' => 14292,
        '被服及び履物' => 13523, '保健医療' => 14392, '交通・通信' => 53213, '教育' => 33198,
        '教養娯楽' => 36710, 'その他' => 51025,
    ];
    public const SURVEY_TOTAL = 362923;
    public const SURVEY_ZH = [
        '食料' => '食物', '住居' => '居住（房租等）', '光熱・水道' => '水電瓦斯', '家具・家事用品' => '家具家事用品',
        '被服及び履物' => '衣服鞋子', '保健医療' => '醫療保健', '交通・通信' => '交通通訊', '教育' => '教育',
        '教養娯楽' => '休閒娛樂', 'その他' => '其他',
    ];

    /** 記帳表的分類／子分類 → 家計調查費目；回傳 null 表示家計調查不算消費支出（保費、稅） */
    public static function surveyCat(string $cat, string $sub): ?string {
        if ($sub === '壽險' || $sub === '國民健康保險稅') return null;
        if ($cat === '稅金與規費') return $sub === '行政手續' ? 'その他' : null;
        if ($cat === '住房') return $sub === '水電瓦斯' ? '光熱・水道' : '住居';
        if ($cat === '通訊與訂閱') return in_array($sub, ['手機', '網路'], true) ? '交通・通信' : ($sub === '影音訂閱' ? '教養娯楽' : 'その他');
        if ($cat === '其他' && $sub === '郵資') return '交通・通信';
        $map = [
            '餐飲' => '食料', '生活用品' => '家具・家事用品', '治裝' => '被服及び履物', '醫療保險' => '保健医療',
            '交通' => '交通・通信', '返台相關' => '交通・通信', '學業與研究' => '教育', '社交與娛樂' => '教養娯楽',
        ];
        return $map[$cat] ?? 'その他';
    }

    public static function isDaily(array $r): bool {
        return !in_array($r[4], self::NON_DAILY_CATS, true) && !in_array($r[5], self::NON_DAILY_SUBS, true);
    }

    /** 平均、中位數、樣本標準差、變異係數、最小、最大、每月趨勢（線性迴歸斜率） */
    public static function describe(array $v): array {
        $n = count($v);
        if (!$n) return ['n' => 0, 'mean' => 0, 'median' => 0, 'sd' => 0, 'cv' => null, 'min' => 0, 'max' => 0, 'slope' => 0];
        $mean = array_sum($v) / $n;
        $s = $v; sort($s);
        $median = $n % 2 ? $s[intdiv($n, 2)] : ($s[$n / 2 - 1] + $s[$n / 2]) / 2;
        $sd = 0;
        if ($n > 1) { foreach ($v as $x) $sd += ($x - $mean) ** 2; $sd = sqrt($sd / ($n - 1)); }
        $slope = 0;
        if ($n > 1) {
            $xm = ($n - 1) / 2; $num = 0; $den = 0;
            foreach (array_values($v) as $i => $x) { $num += ($i - $xm) * ($x - $mean); $den += ($i - $xm) ** 2; }
            $slope = $den ? $num / $den : 0;
        }
        return ['n' => $n, 'mean' => $mean, 'median' => $median, 'sd' => $sd, 'cv' => $mean > 0 && $n > 1 ? $sd / $mean : null,
                'min' => min($v), 'max' => max($v), 'slope' => $slope];
    }

    private array $rows;
    private array $items;
    private array $fixed;
    private array $rates;
    private string $today;

    public function __construct(array $rows, array $items = [], ?string $today = null, array $fixed = [], array $rates = []) {
        $this->rows = $rows;
        $this->items = $items;
        $this->fixed = $fixed;
        $this->rates = $rates;
        $this->today = $today ?? date('Y-m-d');
    }

    /** 有資料的月份（含當月）與「完整月份」（拿來算統計：不含當月，也不含資料從月中才開始的第一個月） */
    public function months(): array {
        $all = [];
        foreach ($this->rows as $r) $all[substr($r[1], 0, 7)] = 1;
        ksort($all);
        $all = array_keys($all);
        $cur = substr($this->today, 0, 7);
        $first = $this->rows ? min(array_map(fn($r) => $r[1], $this->rows)) : null;
        $full = array_values(array_filter($all, function ($m) use ($cur, $first) {
            if ($m >= $cur) return false;
            if ($first && substr($first, 0, 7) === $m && (int)substr($first, 8, 2) > 5) return false;
            return true;
        }));
        return ['all' => $all, 'full' => $full];
    }

    /** 一種模式的完整統計。$dailyOnly：不含房租、機票、旅行、壽險；$noProject：不含有填「專案」的交易 */
    public function build(bool $dailyOnly, bool $noProject = false): array {
        $ms = $this->months();
        $rows = $this->rows;
        if ($dailyOnly) $rows = array_values(array_filter($rows, [self::class, 'isDaily']));
        if ($noProject) $rows = array_values(array_filter($rows, fn($r) => ($r[9] ?? '') === ''));
        $zero = array_fill_keys($ms['all'], 0);
        $total = $zero; $cats = []; $subs = []; $survey = []; $excluded = $zero;
        foreach ($rows as $r) {
            $m = substr($r[1], 0, 7); $v = $r[8];
            $total[$m] += $v;
            $cats[$r[4]] = $cats[$r[4]] ?? $zero; $cats[$r[4]][$m] += $v;
            $sk = $r[4] . '／' . ($r[5] !== '' ? $r[5] : '（未填）');
            $subs[$sk] = $subs[$sk] ?? ['cat' => $r[4], 'm' => $zero]; $subs[$sk]['m'][$m] += $v;
            $sc = self::surveyCat($r[4], $r[5]);
            if ($sc === null) { $excluded[$m] += $v; continue; }
            $survey[$sc] = $survey[$sc] ?? $zero; $survey[$sc][$m] += $v;
        }
        $pick = fn(array $byM) => array_map(fn($m) => $byM[$m] ?? 0, $ms['full']);
        $catOut = [];
        foreach ($cats as $c => $byM) $catOut[] = ['name' => $c, 'm' => $byM, 'stat' => self::describe($pick($byM))];
        usort($catOut, fn($a, $b) => $b['stat']['mean'] <=> $a['stat']['mean'] ?: array_sum($b['m']) <=> array_sum($a['m']));
        $subOut = [];
        foreach ($subs as $k => $o) $subOut[] = ['name' => $k, 'cat' => $o['cat'], 'm' => $o['m'], 'stat' => self::describe($pick($o['m']))];
        usort($subOut, fn($a, $b) => $b['stat']['mean'] <=> $a['stat']['mean']);

        $cmp = [];
        foreach (self::SURVEY as $k => $avg) {
            $mine = self::describe($pick($survey[$k] ?? $zero))['mean'];
            $cmp[] = ['key' => $k, 'name' => self::SURVEY_ZH[$k], 'mine' => $mine, 'avg' => $avg];
        }
        $mineTotal = array_sum(array_column($cmp, 'mine'));
        return [
            'months' => $ms['all'], 'full' => $ms['full'],
            'total' => ['m' => $total, 'stat' => self::describe($pick($total))],
            'cats' => $catOut, 'subs' => $subOut,
            'survey' => ['rows' => $cmp, 'mine' => $mineTotal, 'avg' => self::SURVEY_TOTAL,
                         'excluded' => self::describe($pick($excluded))['mean']],
        ];
    }

    /**
     * 專案（記帳表「專案」欄）：每個專案的總額、各分類、各月、交易明細。
     * 專案不受「只看日常」影響，永遠用全部資料；占比是占全部支出。
     * 橫跨 3 個月以上的算「長期」（例如育兒），顯示每月平均；其餘當作一次性的事件（例如旅行）。
     */
    public function projects(): array {
        $grand = 0; $by = [];
        foreach ($this->rows as $r) {
            $grand += $r[8];
            $p = $r[9] ?? '';
            if ($p === '') continue;
            $o = &$by[$p];
            $o = $o ?? ['name' => $p, 'total' => 0, 'n' => 0, 'cats' => [], 'months' => [], 'first' => $r[1], 'last' => $r[1], 'tx' => []];
            $o['total'] += $r[8]; $o['n']++;
            $o['cats'][$r[4]] = ($o['cats'][$r[4]] ?? 0) + $r[8];
            $m = substr($r[1], 0, 7); $o['months'][$m] = ($o['months'][$m] ?? 0) + $r[8];
            if ($r[1] < $o['first']) $o['first'] = $r[1];
            if ($r[1] > $o['last']) $o['last'] = $r[1];
            $o['tx'][] = [$r[1], $r[2], $r[4] . ($r[5] !== '' ? '／' . $r[5] : ''), $r[8]];
            unset($o);
        }
        $cur = substr($this->today, 0, 7);
        $out = [];
        foreach ($by as $o) {
            arsort($o['cats']); ksort($o['months']);
            usort($o['tx'], fn($a, $b) => strcmp($a[0], $b[0]));
            $o['share'] = $grand ? $o['total'] / $grand : 0;
            $o['ongoing'] = count($o['months']) >= 3;
            $fullM = array_filter(array_keys($o['months']), fn($m) => $m < $cur);
            $o['avg_month'] = $o['ongoing'] && $fullM ? array_sum(array_map(fn($m) => $o['months'][$m], $fullM)) / count($fullM) : null;
            $out[] = $o;
        }
        usort($out, fn($a, $b) => $b['total'] <=> $a['total']);
        return ['grand' => $grand, 'list' => $out];
    }

    /**
     * 保費（記帳表「固定收支」裡子分類是「壽險」的列）：每人每年多少、全家每月多少，換成日圓。
     * 年繳／月繳都換成「每年」再除以 12；換日圓用「匯率」分頁最新月份（和交易表同一套）。
     * 和交易表裡已記錄的壽險扣款是兩個來源，不要相加；$logged 是交易表完整月份壽險的月平均（日圓），只供對照。
     */
    public function premiums(): array {
        $latest = [];
        foreach ($this->rates as $r) { if (!isset($latest[$r[1]]) || $r[0] > $latest[$r[1]][0]) $latest[$r[1]] = [$r[0], $r[2]]; }
        $by = []; $missing = [];
        $jpy = 0.0; $nPolicies = 0; $nPaying = 0;
        foreach ($this->fixed as $f) {
            if ($f[1] !== '支出' || $f[3] !== '壽險') continue;
            $annual = strpos($f[4], '每月') !== false ? $f[5] * 12 : (strpos($f[4], '每年') !== false ? $f[5] : null);
            if ($annual === null) continue;
            $cur = $f[6];
            $perJpy = $cur === 'JPY' ? 1.0 : ($latest[$cur][1] ?? null);
            if ($perJpy === null) { $missing[$cur] = 1; continue; }
            $annualJpy = $annual / $perJpy;
            // 項目寫成「保費｜被保險人｜保單名稱」；只寫「保費（姓名）」或其他格式時整個當作被保險人
            $parts = array_map('trim', explode('｜', $f[0]));
            if (count($parts) >= 3) { $who = $parts[1]; $policy = implode('｜', array_slice($parts, 2)); }
            else { $who = trim(preg_replace('/^保費[（(]?|[）)]$/u', '', $f[0])) ?: $f[0]; $policy = ''; }
            $o = &$by[$who];
            $o = $o ?? ['name' => $who, 'annual' => 0.0, 'cur' => $cur, 'annual_jpy' => 0.0, 'monthly_jpy' => 0.0, 'policies' => []];
            if ($o['cur'] !== $cur) $o['cur'] = '混合';
            $o['annual'] += $annual; $o['annual_jpy'] += $annualJpy; $o['monthly_jpy'] += $annualJpy / 12;
            $o['policies'][] = ['name' => $policy, 'vendor' => $f[7] ?? '', 'code' => $f[8] ?? '', 'annual' => $annual, 'cur' => $cur,
                                'annual_jpy' => $annualJpy, 'paid_up' => $annual == 0];
            unset($o);
            $jpy += $annualJpy; $nPolicies++; if ($annual > 0) $nPaying++;
        }
        $people = array_values($by);
        $ms = $this->months();
        $logged = 0; $n = count($ms['full']);
        foreach ($this->rows as $r) if ($r[5] === '壽險' && in_array(substr($r[1], 0, 7), $ms['full'], true)) $logged += $r[8];
        return [
            'people' => $people, 'annual_jpy' => $jpy, 'monthly_jpy' => $jpy / 12,
            'n_policies' => $nPolicies, 'n_paying' => $nPaying,
            'rate_month' => $latest['TWD'][0] ?? null, 'missing' => array_keys($missing),
            'logged_monthly_jpy' => $n ? $logged / $n : null, 'logged_months' => $n,
        ];
    }

    /** 家庭成員：.env 的 HOUSEHOLD_ADULTS（預設 2）與 HOUSEHOLD_KIDS（小孩生日，逗號分隔，只用來算年齡） */
    public function household(): array {
        $adults = defined('HOUSEHOLD_ADULTS') && HOUSEHOLD_ADULTS !== '' ? (int)HOUSEHOLD_ADULTS : 2;
        $ages = [];
        if (defined('HOUSEHOLD_KIDS') && HOUSEHOLD_KIDS !== '') {
            $now = new DateTimeImmutable($this->today);
            foreach (explode(',', HOUSEHOLD_KIDS) as $b) {
                $b = trim($b);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $b)) continue;
                $d = (new DateTimeImmutable($b))->diff($now);
                $ages[] = $d->y . ' 歲' . ($d->m ? ' ' . $d->m . ' 個月' : '');
            }
        }
        return ['adults' => $adults, 'kids' => count($ages), 'ages' => $ages, 'size' => $adults + count($ages)];
    }

    /** 給 AI 的資料摘要（全部用算好的數字，不含交易 ID、卡號等） */
    public function aiContext(): string {
        $y = fn($x) => '¥' . number_format(round($x));
        $all = $this->build(false);
        $daily = $this->build(true);
        $h = $this->household();
        $L = [];
        $L[] = '今天：' . $this->today . '。單位：日圓（台幣支出已依月均匯率換算）。家庭：東京八王子，大人 ' . $h['adults'] . ' 人、小孩 ' . $h['kids'] . ' 人'
             . ($h['ages'] ? '（' . implode('、', $h['ages']) . '）' : '') . '。';
        $L[] = '資料月份：' . implode('、', $all['months']) . '；用來算統計的完整月份：' . (implode('、', $all['full']) ?: '無') . '（當月尚未結束，收據可能還沒輸入完）。';
        $L[] = '';
        $L[] = '【每月總支出】';
        foreach ($all['months'] as $m) $L[] = "- {$m}：全部 " . $y($all['total']['m'][$m]) . '，日常（不含房租、返台機票、旅行、壽險）' . $y($daily['total']['m'][$m]);
        $s = $all['total']['stat']; $d = $daily['total']['stat'];
        $L[] = '完整月份統計：全部 平均 ' . $y($s['mean']) . '、中位數 ' . $y($s['median']) . '、標準差 ' . $y($s['sd']) . '；日常 平均 ' . $y($d['mean']) . '、中位數 ' . $y($d['median']) . '、標準差 ' . $y($d['sd']);
        $L[] = '';
        $L[] = '【分類逐月】（' . implode(' / ', $all['months']) . '｜完整月份平均｜標準差）';
        foreach ($all['cats'] as $c) $L[] = '- ' . $c['name'] . '：' . implode(' / ', array_map($y, array_values($c['m']))) . '｜' . $y($c['stat']['mean']) . '｜' . $y($c['stat']['sd']);
        $L[] = '';
        $L[] = '【子分類逐月】（前 30 名）';
        foreach (array_slice($all['subs'], 0, 30) as $c) $L[] = '- ' . $c['name'] . '：' . implode(' / ', array_map($y, array_values($c['m']))) . '｜平均 ' . $y($c['stat']['mean']);
        $L[] = '';
        $L[] = '【和日本家計調查比較】' . self::SURVEY_YEAR . ' 年 二人以上世帯中「4 人家庭」的每月平均（全國、平均數，不是中位數）。我們的數字是完整月份平均，保費與稅不算消費支出另計。';
        foreach ($all['survey']['rows'] as $r) $L[] = '- ' . $r['name'] . '：我們 ' . $y($r['mine']) . '，日本 4 人家庭平均 ' . $y($r['avg']);
        $L[] = '- 合計：我們 ' . $y($all['survey']['mine']) . '，日本 4 人家庭平均 ' . $y($all['survey']['avg']) . '；另有保費與稅 每月平均 ' . $y($all['survey']['excluded']);
        $L[] = '注意：家計調查的「居住」平均很低，是因為多數家庭住自有房屋不付房租；家計調查的 4 人家庭小孩年齡不一，教育費多半來自學齡兒童。';

        $pm = $this->premiums();
        if ($pm['people']) {
            $L[] = '';
            $L[] = '【全年保費（記帳表「固定收支」的年繳保費，家人姓名已用成員編號代替，換算日圓用 ' . ($pm['rate_month'] ?? '?') . ' 匯率）】';
            // 不把家人的姓名送給 AI 服務：用「成員 1、2…」（照固定收支的列順序）代替；保單名稱和保險公司會送出（AI 才能回答每張保單的問題）
            foreach ($pm['people'] as $i => $p) {
                $L[] = '- 成員 ' . ($i + 1) . '：每年 ' . number_format($p['annual']) . ' ' . $p['cur'] . '（約 ' . $y($p['annual_jpy']) . '），每月約 ' . $y($p['monthly_jpy']);
                foreach ($p['policies'] as $pol) {
                    $L[] = '    · ' . trim($pol['vendor'] . ' ' . $pol['name']) . '：' . ($pol['paid_up'] ? '已繳清' : '每年 ' . number_format($pol['annual']) . ' ' . $pol['cur']);
                }
            }
            $L[] = '- 共 ' . $pm['n_policies'] . ' 張保單，繳費中 ' . $pm['n_paying'] . ' 張。';
            $L[] = '- 全家合計：每年約 ' . $y($pm['annual_jpy']) . '，每月約 ' . $y($pm['monthly_jpy']);
            if ($pm['logged_monthly_jpy'] !== null) $L[] = '- 另外，交易表裡已記錄的壽險扣款，完整月份平均每月 ' . $y($pm['logged_monthly_jpy']) . '。這是同一筆保費的部分實際扣款紀錄，和上面的年保費是兩個來源，不要相加，也不一定一致（有些保費可能不是用記帳表裡的卡繳）。';
        }
        $pj = $this->projects();
        if ($pj['list']) {
            $L[] = '';
            $L[] = '【專案（記帳表「專案」欄，一筆交易最多一個專案；專案內的支出同時也算在上面的分類和總額裡，不要重複相加）】';
            foreach ($pj['list'] as $o) {
                $cat = implode('、', array_map(fn($k, $v) => $k . ' ' . $y($v), array_keys($o['cats']), $o['cats']));
                $L[] = '- ' . $o['name'] . '：總額 ' . $y($o['total']) . '（占全部支出 ' . round($o['share'] * 100, 1) . '%），' . $o['n'] . ' 筆，' . $o['first'] . ' 到 ' . $o['last']
                     . ($o['avg_month'] !== null ? '，完整月份平均每月 ' . $y($o['avg_month']) : '') . '；分類：' . $cat;
            }
        }

        // 店家與品項（完整月份＋當月，前 15 名）
        $stores = [];
        foreach ($this->rows as $r) { $st = &$stores[$r[2]]; $st['v'] = ($st['v'] ?? 0) + $r[8]; $st['n'] = ($st['n'] ?? 0) + 1; unset($st); }
        uasort($stores, fn($a, $b) => $b['v'] <=> $a['v']);
        $L[] = '';
        $L[] = '【店家花費前 15 名（全部月份）】';
        foreach (array_slice($stores, 0, 15, true) as $k => $o) $L[] = "- {$k}：" . $y($o['v']) . "（{$o['n']} 次）";
        if ($this->items) {
            $txIds = array_flip(array_map(fn($r) => $r[0], $this->rows));
            $it = [];
            foreach ($this->items as $i) {
                if (!isset($txIds[$i[0]])) continue;
                $name = trim(preg_replace('/[（(]\s*原價[^)）]*[)）]/u', '', (string)$i[1]));
                $o = &$it[$name]; $o['v'] = ($o['v'] ?? 0) + (int)$i[3]; $o['n'] = ($o['n'] ?? 0) + 1; unset($o);
            }
            uasort($it, fn($a, $b) => $b['v'] <=> $a['v']);
            $L[] = '';
            $L[] = '【收據品項花費前 25 名（只有有品項明細的收據）】';
            foreach (array_slice($it, 0, 25, true) as $k => $o) $L[] = "- {$k}：" . $y($o['v']) . "（{$o['n']} 次）";
        }
        return implode("\n", $L);
    }
}
