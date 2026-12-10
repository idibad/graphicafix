<?php
/**
 * core/currency_helper.php
 * Multi-Currency to PKR Conversion Layer with Live FX Auto-Cache (12h) & Manual Rate Overrides.
 *
 * Ensures invoice/quotation KPI totals in PKR accurately convert USD, EUR, GBP, AED, SAR, CAD, AUD
 * instead of summing raw foreign-currency numbers as PKR.
 */

if (!function_exists('gfx_default_pkr_rates')) {
    /**
     * Sensible fallback exchange rates (1 unit of currency -> PKR) used only if live API is unreachable.
     */
    function gfx_default_pkr_rates(): array {
        return [
            'PKR' => 1.0000,
            'USD' => 278.5000,
            'EUR' => 302.0000,
            'GBP' => 354.0000,
            'AED' => 75.8000,
            'SAR' => 74.2500,
            'CAD' => 198.0000,
            'AUD' => 181.0000,
        ];
    }
}

if (!function_exists('gfx_ensure_currency_schema')) {
    function gfx_ensure_currency_schema($conn): bool {
        if (!$conn || !($conn instanceof mysqli)) {
            return false;
        }
        static $ready = false;
        if ($ready) {
            return true;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS `currency_exchange_rates` (
            `currency_code` VARCHAR(10) NOT NULL PRIMARY KEY,
            `rate_to_pkr` DECIMAL(14, 4) NOT NULL DEFAULT 1.0000,
            `is_manual` TINYINT(1) NOT NULL DEFAULT 0,
            `source` VARCHAR(40) NOT NULL DEFAULT 'default',
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        if ($ok) {
            foreach (gfx_default_pkr_rates() as $code => $rate) {
                $safeCode = $conn->real_escape_string($code);
                $rVal = number_format((float)$rate, 4, '.', '');
                @$conn->query("INSERT IGNORE INTO `currency_exchange_rates` (`currency_code`, `rate_to_pkr`, `is_manual`, `source`, `updated_at`) VALUES ('{$safeCode}', {$rVal}, 0, 'default', '2000-01-01 00:00:00')");
            }
            $ready = true;
        }
        return $ok;
    }
}

if (!function_exists('gfx_fetch_live_pkr_rates_from_api')) {
    /**
     * Fetch live exchange rates relative to PKR from open.er-api.com (no API key required, 3s timeout).
     * Returns ['USD' => 278.xx, 'EUR' => ..., ...] or null on failure.
     */
    function gfx_fetch_live_pkr_rates_from_api(): ?array {
        $url = 'https://open.er-api.com/v6/latest/PKR';
        $raw = false;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT      => 'Graphicafix-FX/1.0',
            ]);
            $raw = @curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200) {
                $raw = false;
            }
        }
        if ($raw === false) {
            $ctx = stream_context_create(['http' => ['timeout' => 3, 'user_agent' => 'Graphicafix-FX/1.0']]);
            $raw = @file_get_contents($url, false, $ctx);
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['rates']) || !is_array($data['rates'])) {
            return null;
        }

        $supported = array_keys(gfx_default_pkr_rates());
        $out = ['PKR' => 1.0];
        foreach ($supported as $code) {
            if ($code === 'PKR') continue;
            $perPkr = isset($data['rates'][$code]) ? (float)$data['rates'][$code] : 0.0;
            if ($perPkr > 0) {
                $toPkr = round(1.0 / $perPkr, 4);
                if ($toPkr > 0.1 && $toPkr < 100000) {
                    $out[$code] = $toPkr;
                }
            }
        }

        return count($out) > 1 ? $out : null;
    }
}

if (!function_exists('gfx_get_pkr_rates')) {
    /**
     * Load PKR exchange rates from DB cache; automatically refreshes non-manual rates every 12 hours
     * (or immediately when $forceLive = true). If $resetManual = true, also clears manual flags.
     */
    function gfx_get_pkr_rates($conn, bool $forceLive = false, bool $resetManual = false): array {
        $defaults = gfx_default_pkr_rates();
        if (!$conn || !($conn instanceof mysqli)) {
            return ['rates' => $defaults, 'meta' => [], 'updated_at' => null, 'source' => 'default', 'live_synced' => false];
        }

        gfx_ensure_currency_schema($conn);

        $rows = [];
        $res = @$conn->query("SELECT currency_code, rate_to_pkr, is_manual, source, updated_at FROM `currency_exchange_rates`");
        if ($res instanceof mysqli_result) {
            while ($r = $res->fetch_assoc()) {
                $rows[strtoupper(trim($r['currency_code']))] = $r;
            }
        }

        // Determine if auto-rates are stale (> 12 hours old)
        $needsSync = $forceLive;
        if (!$needsSync) {
            $usdRow = $rows['USD'] ?? null;
            if (!$usdRow || empty($usdRow['updated_at']) || strtotime($usdRow['updated_at']) < (time() - 43200)) {
                $needsSync = true;
            }
        }

        $liveSynced = false;
        if ($needsSync) {
            $live = gfx_fetch_live_pkr_rates_from_api();
            if ($live !== null) {
                $liveSynced = true;
                foreach ($live as $code => $val) {
                    if ($code === 'PKR') continue;
                    $isMan = !empty($rows[$code]['is_manual']) && !$resetManual;
                    if ($isMan) continue;
                    $st = $conn->prepare("
                        INSERT INTO `currency_exchange_rates` (`currency_code`, `rate_to_pkr`, `is_manual`, `source`, `updated_at`)
                        VALUES (?, ?, 0, 'live_api', NOW())
                        ON DUPLICATE KEY UPDATE `rate_to_pkr` = VALUES(`rate_to_pkr`), `is_manual` = 0, `source` = 'live_api', `updated_at` = NOW()
                    ");
                    if ($st) {
                        $st->bind_param('sd', $code, $val);
                        $st->execute();
                        $st->close();
                    }
                    $rows[$code] = [
                        'currency_code' => $code,
                        'rate_to_pkr'   => $val,
                        'is_manual'     => 0,
                        'source'        => 'live_api',
                        'updated_at'    => date('Y-m-d H:i:s'),
                    ];
                }
            } else {
                // Touch updated_at on default rows so we don't retry the failing network call on every single page load (backoff 30m)
                $backoffTs = date('Y-m-d H:i:s', time() - 41400);
                @$conn->query("UPDATE `currency_exchange_rates` SET `updated_at` = '{$backoffTs}' WHERE `is_manual` = 0 AND `updated_at` < DATE_SUB(NOW(), INTERVAL 12 HOUR)");
            }
        }

        $rates = $defaults;
        $latestTs = null;
        $primarySource = 'default';
        foreach ($rows as $code => $r) {
            $val = (float)($r['rate_to_pkr'] ?? 0);
            if ($val > 0) {
                $rates[$code] = $val;
            }
            if ($code !== 'PKR' && !empty($r['updated_at']) && $r['updated_at'] !== '2000-01-01 00:00:00') {
                if ($latestTs === null || strtotime($r['updated_at']) > strtotime($latestTs)) {
                    $latestTs = $r['updated_at'];
                    $primarySource = (string)($r['source'] ?? 'default');
                }
            }
        }
        $rates['PKR'] = 1.0;

        return [
            'rates'       => $rates,
            'meta'        => $rows,
            'updated_at'  => $latestTs,
            'source'      => $primarySource,
            'live_synced' => $liveSynced,
        ];
    }
}

if (!function_exists('gfx_save_manual_pkr_rates')) {
    function gfx_save_manual_pkr_rates(mysqli $conn, array $inputRates): int {
        gfx_ensure_currency_schema($conn);
        $allowed = array_keys(gfx_default_pkr_rates());
        $saved = 0;
        foreach ($inputRates as $code => $val) {
            $code = strtoupper(trim((string)$code));
            if ($code === 'PKR' || !in_array($code, $allowed, true)) continue;
            $num = round((float)$val, 4);
            if ($num <= 0 || $num > 100000) continue;
            $st = $conn->prepare("
                INSERT INTO `currency_exchange_rates` (`currency_code`, `rate_to_pkr`, `is_manual`, `source`, `updated_at`)
                VALUES (?, ?, 1, 'manual', NOW())
                ON DUPLICATE KEY UPDATE `rate_to_pkr` = VALUES(`rate_to_pkr`), `is_manual` = 1, `source` = 'manual', `updated_at` = NOW()
            ");
            if ($st) {
                $st->bind_param('sd', $code, $num);
                $st->execute();
                $st->close();
                $saved++;
            }
        }
        return $saved;
    }
}

if (!function_exists('gfx_to_pkr')) {
    function gfx_to_pkr(float $amount, ?string $currency, array $rates): float {
        $code = strtoupper(trim((string)($currency ?: 'PKR')));
        $mult = isset($rates[$code]) ? (float)$rates[$code] : 1.0;
        return $amount * $mult;
    }
}

if (!function_exists('gfx_pkr_sql_multiplier')) {
    /**
     * Build a safe SQL CASE expression that returns the PKR exchange rate for a currency column.
     * Example usage: SUM(total_amount * {$fxMult})
     */
    function gfx_pkr_sql_multiplier(string $currencyColumn, array $rates): string {
        $safeCol = preg_replace('/[^a-zA-Z0-9_.`]/', '', $currencyColumn) ?: 'currency';
        $cases = [];
        foreach ($rates as $code => $rate) {
            $c = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)$code));
            if ($c === '' || $c === 'PKR') continue;
            $r = number_format((float)$rate, 4, '.', '');
            $cases[] = "WHEN '{$c}' THEN {$r}";
        }
        if (empty($cases)) {
            return '1.0000';
        }
        return "(CASE UPPER(TRIM(COALESCE({$safeCol}, 'PKR'))) " . implode(' ', $cases) . " ELSE 1.0000 END)";
    }
}
