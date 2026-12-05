<?php
// src/AssetService.php
// 帳戶與餘額快照。加密貨幣也是一般帳戶（type = Crypto，幣別填 BTC/ETH 等）。
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ExchangeRateService.php';
require_once __DIR__ . '/PriceService.php';

class AssetService {
    private $pdo;
    // 擴充允許的類型
    private const VALID_TYPES = ['Cash', 'Stock', 'Bond', 'Crypto', 'RealEstate', 'Property', 'Insurance', 'Investment', 'Liability'];

    public function __construct() {
        $this->pdo = Database::getInstance()->getConnection();
    }

    public function sanitizeAssetType(string $input): string {
        $input = trim($input);

        if (in_array($input, self::VALID_TYPES)) {
            return $input;
        }

        // 更新中文映射
        $map = [
            '現金' => 'Cash', '活存' => 'Cash', '銀行' => 'Cash',
            '投資' => 'Investment',
            '股票' => 'Stock', '證券' => 'Stock', '美股' => 'Stock', '台股' => 'Stock',
            '債券' => 'Bond', '債' => 'Bond',
            '加密貨幣' => 'Crypto', '虛擬貨幣' => 'Crypto', '幣' => 'Crypto',
            '房地產' => 'RealEstate', '不動產' => 'RealEstate', '保險' => 'Insurance',
            '負債' => 'Liability', '房貸' => 'Liability', '車貸' => 'Liability',
            '卡債' => 'Liability', '借款' => 'Liability',
        ];
        
        $standardized = $map[$input] ?? 'Cash';
        return in_array($standardized, self::VALID_TYPES) ? $standardized : 'Cash';
    }

    /**
     * 儲存一筆餘額快照。
     * 主表 accounts 永遠代表「最新一筆快照」：帳戶還不存在、或這筆日期不早於該帳戶最新快照時才更新主表。
     * 補登過去的日期只會寫進歷史，不會蓋掉較新的餘額。
     */
    public function upsertAccountBalance(int $userId, string $name, float $balance, string $type, string $currencyUnit, ?string $snapshotDate = null): bool {
        $assetType = $this->sanitizeAssetType($type);
        $unit = strtoupper($currencyUnit);
        $date = $snapshotDate ?? date('Y-m-d');
        $updatedAt = ($date === date('Y-m-d')) ? date('Y-m-d H:i:s') : $date . ' 00:00:00';

        try {
            $this->pdo->beginTransaction();

            // 帳戶以（名稱＋幣別）識別，與資料表的唯一鍵一致；沿用原本的帳本 ledger_id
            $stmt = $this->pdo->prepare("SELECT id, ledger_id FROM accounts WHERE user_id = ? AND name = ? AND currency_unit = ?");
            $stmt->execute([$userId, $name, $unit]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $ledgerId = $existing['ledger_id'] ?? null;

            $stmt = $this->pdo->prepare("SELECT MAX(snapshot_date) FROM account_balance_history WHERE user_id = ? AND account_name = ? AND currency_unit = ?");
            $stmt->execute([$userId, $name, $unit]);
            $latest = $stmt->fetchColumn();

            // 1. 主表：新帳戶，或這筆不早於最新快照時才更新
            if (!$existing) {
                $this->pdo->prepare("INSERT INTO accounts (user_id, ledger_id, name, type, balance, currency_unit, last_updated_at)
                                     VALUES (?, NULL, ?, ?, ?, ?, ?)")
                    ->execute([$userId, $name, $assetType, $balance, $unit, $updatedAt]);
            } elseif (!$latest || $date >= $latest) {
                $this->pdo->prepare("UPDATE accounts SET balance = ?, type = ?, last_updated_at = ? WHERE id = ?")
                    ->execute([$balance, $assetType, $updatedAt, $existing['id']]);
            } else {
                // 補登舊日期：只同步類型（last_updated_at 有 ON UPDATE，要明確保留）
                $this->pdo->prepare("UPDATE accounts SET type = ?, last_updated_at = last_updated_at WHERE id = ?")
                    ->execute([$assetType, $existing['id']]);
            }

            // 2. 歷史：同一天同帳戶覆蓋
            $this->pdo->prepare("DELETE FROM account_balance_history
                                 WHERE user_id = ? AND account_name = ? AND currency_unit = ? AND snapshot_date = ?")
                ->execute([$userId, $name, $unit, $date]);
            $this->pdo->prepare("INSERT INTO account_balance_history (user_id, ledger_id, account_name, balance, currency_unit, snapshot_date, type)
                                 VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([$userId, $ledgerId, $name, $balance, $unit, $date, $assetType]);

            $this->pdo->commit();
            return true;

        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log("AssetService UPSERT failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * 取得歷史淨值趨勢（每日重播計算；長週期只取每月 1/15 號，$daily=true 時回傳每一天）
     */
    public function getAssetHistory(int $userId, string $range = '1y', bool $daily = false): array {
        // 1. 計算查詢範圍
        $now = new DateTime();
        $today = $now->format('Y-m-d');
        
        $intervalStr = '-1 year';
        if ($range === '1m') $intervalStr = '-1 month';
        if ($range === '6m') $intervalStr = '-6 months';
        
        $startDate = (new DateTime())->modify($intervalStr)->format('Y-m-d');

        // 2. 撈取該用戶 "所有" 歷史資料 (為了正確計算期初餘額，必須從頭撈)
        $sql = "SELECT snapshot_date, account_name, balance, currency_unit, type 
                FROM account_balance_history 
                WHERE user_id = :userId 
                ORDER BY snapshot_date ASC, id ASC";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':userId' => $userId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($rows)) {
                return ['labels' => [], 'data' => []];
            }

            // 負債帳戶要扣除（歷史表沒有類型，從主表取得）
            // 帳戶以「名稱|幣別」為鍵；只計入目前還存在的帳戶
            $typeStmt = $this->pdo->prepare("SELECT CONCAT(name, '|', currency_unit), type FROM accounts WHERE user_id = :userId");
            $typeStmt->execute([':userId' => $userId]);
            $accountTypes = $typeStmt->fetchAll(PDO::FETCH_KEY_PAIR);

            // 3. 準備工具
            $rateService = new ExchangeRateService();
            $usdTwdRate = $rateService->getUsdTwdRate();
            
            // 資料分組
            $historyByDate = [];
            $firstDateInData = null;
            foreach ($rows as $row) {
                $d = $row['snapshot_date'];
                if (!$firstDateInData) $firstDateInData = $d;
                $historyByDate[$d][] = $row;
            }

            // 4. 重播 (Replay)
            // 確保從資料最早那天開始算，才不會漏掉舊餘額
            $replayStart = min($firstDateInData, $startDate);
            
            $period = new DatePeriod(
                new DateTime($replayStart),
                new DateInterval('P1D'), // 🌟 依然每天跑，確保餘額狀態連續
                (new DateTime($today))->modify('+1 day')
            );

            $currentBalances = [];
            $chartLabels = [];
            $chartData = [];

            foreach ($period as $dt) {
                $currentDate = $dt->format('Y-m-d');
                $dayOfMonth = $dt->format('d'); // 取得日期 (01, 02... 31)

                // A. 狀態更新 (每日都要做，不能跳過)
                if (isset($historyByDate[$currentDate])) {
                    foreach ($historyByDate[$currentDate] as $record) {
                        $acc = $record['account_name'] . '|' . strtoupper($record['currency_unit']);
                        if (!isset($accountTypes[$acc])) continue;
                        $currentBalances[$acc] = [
                            'balance' => (float)$record['balance'],
                            'unit' => strtoupper($record['currency_unit'])
                        ];
                    }
                }

                // B. 輸出過濾 (決定這一天要不要畫在圖上)
                if ($currentDate >= $startDate && $currentDate >= $firstDateInData) {
                    
                    // 預設規則：若是 '1m' 短週期，依然顯示每天 (不然點會太少)
                    $shouldRecord = true;

                    // 🟢 針對長週期 (6m, 1y) 實施減量：只取 1號、15號、以及今天
                    if ($range !== '1m' && !$daily) {
                        $shouldRecord = ($dayOfMonth === '01' || $dayOfMonth === '15' || $currentDate === $today || $currentDate === $firstDateInData);
                    }

                    if ($shouldRecord) {
                        $dailyTotalTwd = 0.0;
                        
                        foreach ($currentBalances as $accName => $accData) {
                            $bal = $accData['balance'];
                            $curr = $accData['unit'];
                            try {
                                $rateToUSD = $rateService->getRateToUSD($curr);
                                $valTwd = $bal * $rateToUSD * $usdTwdRate;
                                if (($accountTypes[$accName] ?? '') === 'Liability') {
                                    $dailyTotalTwd -= $valTwd;
                                } else {
                                    $dailyTotalTwd += $valTwd;
                                }
                            } catch (Exception $e) {}
                        }

                        $chartLabels[] = $currentDate;
                        $chartData[] = round($dailyTotalTwd, 0);
                    }
                }
            }

            return [
                'labels' => $chartLabels,
                'data' => $chartData
            ];

        } catch (PDOException $e) {
            error_log("getAssetHistory Error: " . $e->getMessage());
            return ['labels' => [], 'data' => []];
        }
    }
    
    public function getNetWorthSummary(int $userId): array {
        $rateService = new ExchangeRateService(); 
        $sql = "SELECT type, currency_unit, SUM(balance) as total 
                FROM accounts 
                WHERE user_id = :userId 
                GROUP BY type, currency_unit 
                ORDER BY currency_unit, type";
    
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':userId' => $userId]);
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
            $summary = [];
            $globalNetWorthUSD = 0.0;
            $usdTwdRate = $rateService->getUsdTwdRate();
            
            // 統計變數
            $totalCash = 0.0;
            $totalInvest = 0.0; 
            $totalAssets = 0.0;
            $totalLiabilities = 0.0;

            // 新圖表需要的統計變數
            $totalStock = 0.0;
            $totalBond = 0.0;
            $totalTwInvest = 0.0; 
            $totalOverseasInvest = 0.0; 
            $totalCrypto = 0.0;
    
            foreach ($results as $row) {
                $currency = $row['currency_unit'];
                $type = $row['type'];
                $total = (float)$row['total'];
                
                $rateToUSD = $rateService->getRateToUSD($currency);
                $usdValue = $total * $rateToUSD;
                $twdValue = $usdValue * $usdTwdRate;
    
                if (!isset($summary[$currency])) {
                    $summary[$currency] = [
                        'assets' => 0.0, 'liabilities' => 0.0, 'net_worth' => 0.0, 
                        'usd_total' => 0.0, 'twd_total' => 0.0
                    ];
                }
                
                if ($type === 'Liability') {
                    $summary[$currency]['liabilities'] += $total;
                    $summary[$currency]['net_worth'] -= $total;
                    $globalNetWorthUSD -= $usdValue;
                    $totalLiabilities += $twdValue;
                } else {
                    $summary[$currency]['assets'] += $total;
                    $summary[$currency]['net_worth'] += $total;
                    $globalNetWorthUSD += $usdValue;
                    $totalAssets += $twdValue;

                    // 分類統計
                    if ($type === 'Cash') {
                        $totalCash += $twdValue;
                    } else {
                        // 廣義投資
                        $totalInvest += $twdValue;

                        if ($type === 'Stock' || $type === 'Investment') {
                            $totalStock += $twdValue;
                        } elseif ($type === 'Bond') {
                            $totalBond += $twdValue;
                        } elseif ($type === 'Crypto') {
                            $totalCrypto += $twdValue;
                        }

                        // 統計地區：非 TWD 皆視為海外投資（加密貨幣不算地區）
                        if ($type === 'Crypto' || !$rateService->isFiat($currency)) {
                            // 不列入地區配置
                        } elseif ($currency === 'TWD') {
                            $totalTwInvest += $twdValue;
                        } else {
                            $totalOverseasInvest += $twdValue;
                        }
                    }
                }
                
                $summary[$currency]['usd_total'] += $usdValue;
                $summary[$currency]['twd_total'] += $twdValue;
            }
    
            $globalNetWorthTWD = $globalNetWorthUSD * $usdTwdRate;
    
            return [
                'breakdown' => $summary, 
                'global_twd_net_worth' => $globalNetWorthTWD,
                'usdTwdRate' => $usdTwdRate,
                'charts' => [
                    'cash' => $totalCash,
                    'investment' => $totalInvest,
                    'total_assets' => $totalAssets,
                    'total_liabilities' => $totalLiabilities,
                    'stock' => $totalStock,
                    'bond' => $totalBond,
                    'tw_invest' => $totalTwInvest,
                    'overseas_invest' => $totalOverseasInvest,
                    'crypto' => $totalCrypto
                ]
            ];
        } catch (PDOException $e) {
            error_log("AssetService query failed: " . $e->getMessage());
            return ['breakdown' => [], 'global_twd_net_worth' => 0.0, 'usdTwdRate' => 32.0, 'charts' => []];
        }
    }


    public function getAccounts(int $userId, bool $forcePrices = false): array {
        $sql = "SELECT name, type, balance, currency_unit, last_updated_at, symbol, quantity, cost_basis
                FROM accounts 
                WHERE user_id = :userId 
                ORDER BY type ASC, balance DESC";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':userId' => $userId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return [];
        }

        $rateService = new ExchangeRateService();
        $usdTwd = $rateService->getUsdTwdRate();

        // 用股數記錄的帳戶：依最新股價重算市值；市值變了就寫入今天的快照，淨值趨勢才會跟著股價動
        $items = [];
        foreach ($rows as $r) if (self::isHolding($r)) $items[] = [$r['symbol'], $r['currency_unit']];
        $prices = $items ? (new PriceService())->getPrices($items, $forcePrices) : [];

        foreach ($rows as &$row) {
            $row['symbol'] = (string)($row['symbol'] ?? '');
            $row['quantity'] = (float)($row['quantity'] ?? 0);
            $row['cost_basis'] = (float)($row['cost_basis'] ?? 0);
            $row['holding'] = self::isHolding($row);
            $row['price'] = null;
            if ($row['holding']) {
                $p = $prices[strtoupper($row['symbol']) . '|' . strtoupper($row['currency_unit'])] ?? null;
                if ($p) {
                    $price = $this->convertPrice($rateService, $p['price'], $p['currency'], $row['currency_unit']);
                    $row['price'] = $price;
                    $row['price_updated_at'] = $p['updated_at'] ?? null;
                    $value = round($row['quantity'] * $price, 2);
                    if (abs($value - (float)$row['balance']) >= 0.5) {
                        if ($this->upsertAccountBalance($userId, $row['name'], $value, $row['type'], $row['currency_unit'], date('Y-m-d'))) {
                            $row['balance'] = $value;
                            $row['last_updated_at'] = date('Y-m-d H:i:s');
                        }
                    }
                }
            }
            // 附上換算成台幣的金額（負債也是正數，由前端扣除）
            $row['twd_value'] = round((float)$row['balance'] * $rateService->getRateToUSD($row['currency_unit']) * $usdTwd, 0);
        }
        unset($row);
        return $rows;
    }

    /**
     * 某段期間淨值變動的來源（全部由程式計算，不交給 AI）。
     * 起點用「該日期或之前最近一筆快照」，起點和現在都用現在的匯率換算，所以匯率本身的變動不計入。
     * 資料比要求的起點晚才開始時，起點縮短成第一筆資料那天（shortened = true）。
     * 回傳 ok=false 時 reason 說明原因。
     */
    public function getChangeBreakdown(int $userId, array $accounts, string $range): array {
        $modifier = ['1m' => '-1 month', '6m' => '-6 months', '1y' => '-1 year'][$range] ?? '-1 month';
        $requested = date('Y-m-d', strtotime($modifier));
        $today = date('Y-m-d');
        try {
            $st = $this->pdo->prepare("SELECT MIN(snapshot_date) FROM account_balance_history WHERE user_id = ?");
            $st->execute([$userId]);
            $firstDate = $st->fetchColumn();
            if (!$firstDate) return ['ok' => false, 'reason' => '還沒有歷史快照'];
            $start = max($requested, $firstDate);
            if ($start >= $today) return ['ok' => false, 'reason' => '歷史資料不到一天，還不能比較'];

            $st = $this->pdo->prepare("SELECT h.account_name, h.currency_unit, h.balance
                FROM account_balance_history h
                JOIN (SELECT account_name, currency_unit, MAX(snapshot_date) d FROM account_balance_history
                      WHERE user_id = ? AND snapshot_date <= ? GROUP BY account_name, currency_unit) m
                  ON m.account_name = h.account_name AND m.currency_unit = h.currency_unit AND m.d = h.snapshot_date
                WHERE h.user_id = ? ORDER BY h.id");
            $st->execute([$userId, $start, $userId]);
            $base = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $base[$r['account_name'] . '|' . strtoupper($r['currency_unit'])] = (float)$r['balance'];
        } catch (PDOException $e) {
            error_log('getChangeBreakdown failed: ' . $e->getMessage());
            return ['ok' => false, 'reason' => '讀取歷史資料失敗'];
        }

        $rates = new ExchangeRateService();
        $usdTwd = $rates->getUsdTwdRate();
        $byType = []; $movers = []; $netStart = 0.0; $netEnd = 0.0;
        foreach ($accounts as $a) {
            $sign = $a['type'] === 'Liability' ? -1 : 1;
            $key = $a['name'] . '|' . strtoupper($a['currency_unit']);
            $isNew = !array_key_exists($key, $base);
            $startTwd = $isNew ? 0.0 : round($base[$key] * $rates->getRateToUSD($a['currency_unit']) * $usdTwd) * $sign;
            $endTwd = (float)$a['twd_value'] * $sign;
            $type = in_array($a['type'], self::VALID_TYPES, true) ? $a['type'] : 'Investment';
            $byType[$type] = $byType[$type] ?? ['start' => 0.0, 'end' => 0.0];
            $byType[$type]['start'] += $startTwd;
            $byType[$type]['end'] += $endTwd;
            $netStart += $startTwd; $netEnd += $endTwd;
            if (abs($endTwd - $startTwd) >= 1) {
                $movers[] = ['name' => $a['name'], 'currency' => $a['currency_unit'], 'type' => $type, 'holding' => !empty($a['holding']),
                             'start' => $startTwd, 'end' => $endTwd, 'delta' => $endTwd - $startTwd, 'is_new' => $isNew];
            }
        }
        foreach ($byType as $t => &$v) $v['delta'] = $v['end'] - $v['start'];
        unset($v);
        uasort($byType, fn($x, $y) => abs($y['delta']) <=> abs($x['delta']));
        usort($movers, fn($x, $y) => abs($y['delta']) <=> abs($x['delta']));

        return [
            'ok' => true, 'range' => $range, 'start_date' => $start, 'end_date' => $today,
            'shortened' => $firstDate > $requested, 'first_date' => $firstDate,
            'net_start' => $netStart, 'net_end' => $netEnd, 'net_change' => $netEnd - $netStart,
            'by_type' => $byType, 'movers' => array_slice($movers, 0, 5),
        ];
    }

    /**
     * 負債帳戶的利率與每月還款（loan_terms 表，自動建立）。
     * 回傳 "名稱|幣別" => ['rate' => 年利率（%）, 'payment' => 每月還款（帳戶幣別；0 代表只繳利息）]
     */
    public function getLoanTerms(int $userId): array {
        try {
            $this->ensureLoanTerms();
            $st = $this->pdo->prepare("SELECT account_name, currency_unit, annual_rate, monthly_payment FROM loan_terms WHERE user_id = ?");
            $st->execute([$userId]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[$r['account_name'] . '|' . strtoupper($r['currency_unit'])] = ['rate' => (float)$r['annual_rate'], 'payment' => (float)$r['monthly_payment']];
            }
            return $out;
        } catch (PDOException $e) {
            error_log('getLoanTerms failed: ' . $e->getMessage());
            return [];
        }
    }

    /** $rate 或 $payment 為 null 代表清除這個帳戶的設定 */
    public function setLoanTerms(int $userId, string $name, string $currency, ?float $rate, ?float $payment): bool {
        try {
            $this->ensureLoanTerms();
            if ($rate === null && $payment === null) {
                return $this->pdo->prepare("DELETE FROM loan_terms WHERE user_id = ? AND account_name = ? AND currency_unit = ?")
                    ->execute([$userId, $name, strtoupper($currency)]);
            }
            return $this->pdo->prepare("INSERT INTO loan_terms (user_id, account_name, currency_unit, annual_rate, monthly_payment) VALUES (?, ?, ?, ?, ?)
                                        ON DUPLICATE KEY UPDATE annual_rate = VALUES(annual_rate), monthly_payment = VALUES(monthly_payment)")
                ->execute([$userId, $name, strtoupper($currency), $rate ?? 0, $payment ?? 0]);
        } catch (PDOException $e) {
            error_log('setLoanTerms failed: ' . $e->getMessage());
            return false;
        }
    }

    private function ensureLoanTerms(): void {
        static $done = false;
        if ($done) return;
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS loan_terms (
            user_id INT NOT NULL,
            account_name VARCHAR(100) NOT NULL,
            currency_unit VARCHAR(10) NOT NULL,
            annual_rate DECIMAL(6,3) NOT NULL DEFAULT 0,
            monthly_payment DECIMAL(20,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (user_id, account_name, currency_unit)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $done = true;
    }

    public static function isHolding(array $a): bool {
        return trim((string)($a['symbol'] ?? '')) !== '' && (float)($a['quantity'] ?? 0) > 0;
    }

    /** 股價換成帳戶幣別（例如帳戶記 TWD、股票報價是 USD） */
    public function convertPrice(ExchangeRateService $rates, float $price, string $from, string $to): float {
        $from = strtoupper($from); $to = strtoupper($to);
        if ($from === '' || $from === $to) return $price;
        $toUsd = $rates->getRateToUSD($to);
        return $toUsd > 0 ? $price * $rates->getRateToUSD($from) / $toUsd : $price;
    }

    /**
     * 設定帳戶的持股（代號、股數、成本總額）。symbol 為空字串代表改回直接填市值。
     */
    public function setHolding(int $userId, string $name, string $currency, string $symbol, float $quantity, float $costBasis): bool {
        try {
            $sym = strtoupper(trim($symbol));
            return $this->pdo->prepare("UPDATE accounts SET symbol = ?, quantity = ?, cost_basis = ?, last_updated_at = last_updated_at
                                        WHERE user_id = ? AND name = ? AND currency_unit = ?")
                ->execute([$sym === '' ? null : $sym, $sym === '' ? 0 : $quantity, $sym === '' ? 0 : $costBasis, $userId, $name, strtoupper($currency)]);
        } catch (PDOException $e) {
            error_log('setHolding failed: ' . $e->getMessage());
            return false;
        }
    }

    public function deleteAccount(int $userId, string $name, string $currency): bool {
        // 連同歷史快照一起刪除，避免已刪帳戶還算進淨值趨勢
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare("DELETE FROM account_balance_history WHERE user_id = ? AND account_name = ? AND currency_unit = ?")
                ->execute([$userId, $name, $currency]);
            $ok = $this->pdo->prepare("DELETE FROM accounts WHERE user_id = ? AND name = ? AND currency_unit = ?")
                ->execute([$userId, $name, $currency]);
            $this->pdo->commit();
            if ($ok) $this->setLoanTerms($userId, $name, $currency, null, null);
            return $ok;
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            return false;
        }
    }

    /**
     * 取得單一帳戶的歷史快照（最新 50 筆）
     */
    public function getAccountSnapshots(int $userId, string $accountName, string $currency, int $limit = 50): array {
        $sql = "SELECT account_name, balance, currency_unit, snapshot_date
                FROM account_balance_history
                WHERE user_id = :userId AND account_name = :name AND currency_unit = :cur
                ORDER BY snapshot_date DESC
                LIMIT :limit";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':userId', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':name', $accountName, PDO::PARAM_STR);
            $stmt->bindValue(':cur', $currency, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getAccountSnapshots Error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * 刪除單筆歷史快照，主表改回剩下最新的一筆
     */
    public function deleteSnapshot(int $userId, string $accountName, string $currency, string $snapshotDate): bool {
        return $this->deleteSnapshots($userId, $accountName, $currency, [$snapshotDate]) > 0;
    }

    /**
     * 一次刪除多筆歷史快照，主表改回剩下最新的一筆。回傳刪除筆數。
     */
    public function deleteSnapshots(int $userId, string $accountName, string $currency, array $dates): int {
        $dates = array_values(array_unique(array_filter($dates, fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d))));
        if (!$dates) return 0;
        try {
            $this->pdo->beginTransaction();
            $in = implode(',', array_fill(0, count($dates), '?'));
            $st = $this->pdo->prepare("DELETE FROM account_balance_history
                                       WHERE user_id = ? AND account_name = ? AND currency_unit = ? AND snapshot_date IN ($in)");
            $st->execute(array_merge([$userId, $accountName, $currency], $dates));
            $n = $st->rowCount();

            $stmt = $this->pdo->prepare("SELECT balance, snapshot_date FROM account_balance_history
                                         WHERE user_id = ? AND account_name = ? AND currency_unit = ?
                                         ORDER BY snapshot_date DESC, id DESC LIMIT 1");
            $stmt->execute([$userId, $accountName, $currency]);
            if ($last = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $this->pdo->prepare("UPDATE accounts SET balance = ?, last_updated_at = ? WHERE user_id = ? AND name = ? AND currency_unit = ?")
                    ->execute([$last['balance'], $last['snapshot_date'] . ' 00:00:00', $userId, $accountName, $currency]);
            }
            $this->pdo->commit();
            return $n;
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            error_log("deleteSnapshots failed: " . $e->getMessage());
            return 0;
        }
    }
}
?>