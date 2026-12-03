<?php
/**
 * Production Web Push Service (Pure PHP 8.2: VAPID ES256 + RFC 8291 aes128gcm)
 * Handles schema auto-migration, VAPID key management, subscription storage,
 * template management, batch curl_multi dispatch, scheduling, and analytics.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';

class WebPushService {
    private static $schemaChecked = false;

    // --- Base64URL Helpers ---

    public static function base64UrlEncode($binary) {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode($encoded) {
        $encoded = strtr(trim((string)$encoded), '-_', '+/');
        $pad = strlen($encoded) % 4;
        if ($pad > 0) {
            $encoded .= str_repeat('=', 4 - $pad);
        }
        return base64_decode($encoded, true);
    }

    // --- OpenSSL Config Helper (for Windows XAMPP & Linux compatibility) ---

    private static function createEcKey() {
        $opts = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC
        ];
        $key = @openssl_pkey_new($opts);
        if ($key) {
            return $key;
        }
        $candidates = [
            getenv('OPENSSL_CONF') ?: null,
            'C:/xampp/php/extras/openssl/openssl.cnf',
            'C:/xampp/apache/conf/openssl.cnf',
            '/etc/ssl/openssl.cnf'
        ];
        foreach ($candidates as $cnf) {
            if ($cnf && is_file($cnf)) {
                $opts['config'] = $cnf;
                $key = @openssl_pkey_new($opts);
                if ($key) {
                    return $key;
                }
            }
        }
        throw new RuntimeException('Unable to initialize OpenSSL EC (prime256v1) key generator.');
    }

    // --- Schema Auto-Migration (Safe on existing live databases) ---

    public static function ensureSchema() {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;
        $db = getDB();

        // Ensure settings columns exist
        try {
            $cols = $db->query("SHOW COLUMNS FROM `settings`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('vapid_public_key', $cols, true)) {
                $db->exec("ALTER TABLE `settings` ADD COLUMN `vapid_public_key` VARCHAR(255) NULL");
            }
            if (!in_array('vapid_private_key', $cols, true)) {
                $db->exec("ALTER TABLE `settings` ADD COLUMN `vapid_private_key` VARCHAR(255) NULL");
            }
            if (!in_array('vapid_subject', $cols, true)) {
                $db->exec("ALTER TABLE `settings` ADD COLUMN `vapid_subject` VARCHAR(150) NULL DEFAULT 'mailto:admin@bus.mykshethra.com'");
            }
            if (!in_array('push_cron_token', $cols, true)) {
                $db->exec("ALTER TABLE `settings` ADD COLUMN `push_cron_token` VARCHAR(100) NULL");
            }
        } catch (Throwable $e) {
            // Ignore if columns already exist
        }

        // Ensure tables exist
        $db->exec("CREATE TABLE IF NOT EXISTS `push_subscriptions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NULL,
            `endpoint` VARCHAR(512) NOT NULL,
            `endpoint_hash` CHAR(64) NOT NULL,
            `p256dh_key` VARCHAR(255) NOT NULL,
            `auth_key` VARCHAR(255) NOT NULL,
            `device_info` VARCHAR(255) NULL,
            `browser_name` VARCHAR(60) NULL,
            `platform` VARCHAR(60) NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `subscribed_at` DATETIME NOT NULL,
            `last_used_at` DATETIME NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_endpoint_hash` (`endpoint_hash`),
            KEY `idx_user_id` (`user_id`),
            KEY `idx_is_active` (`is_active`),
            KEY `idx_browser_platform` (`browser_name`, `platform`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->exec("CREATE TABLE IF NOT EXISTS `push_notifications` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `title` VARCHAR(160) NOT NULL,
            `message` TEXT NOT NULL,
            `image_url` VARCHAR(512) NULL,
            `icon_url` VARCHAR(512) NULL,
            `target_url` VARCHAR(512) NULL,
            `audience_type` ENUM('all', 'registered', 'guest', 'selected') NOT NULL DEFAULT 'all',
            `selected_user_ids` TEXT NULL,
            `send_mode` ENUM('immediate', 'scheduled', 'test') NOT NULL DEFAULT 'immediate',
            `status` ENUM('pending', 'processing', 'sent', 'partial', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
            `scheduled_at` DATETIME NULL,
            `sent_at` DATETIME NULL,
            `total_targeted` INT NOT NULL DEFAULT 0,
            `accepted_count` INT NOT NULL DEFAULT 0,
            `failed_count` INT NOT NULL DEFAULT 0,
            `delivery_confirmed_count` INT NOT NULL DEFAULT 0,
            `click_count` INT NOT NULL DEFAULT 0,
            `idempotency_key` VARCHAR(64) NULL,
            `error_summary` TEXT NULL,
            `created_by_admin_id` INT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_idempotency_key` (`idempotency_key`),
            KEY `idx_status_scheduled` (`status`, `scheduled_at`),
            KEY `idx_audience_type` (`audience_type`),
            KEY `idx_created_at` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->exec("CREATE TABLE IF NOT EXISTS `push_notification_deliveries` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `notification_id` INT NOT NULL,
            `subscription_id` INT NOT NULL,
            `status` ENUM('accepted', 'failed', 'expired') NOT NULL,
            `http_status` INT NULL,
            `error_message` VARCHAR(255) NULL,
            `clicked_at` DATETIME NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_notif_sub` (`notification_id`, `subscription_id`),
            KEY `idx_notification_id` (`notification_id`),
            KEY `idx_subscription_id` (`subscription_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->exec("CREATE TABLE IF NOT EXISTS `push_templates` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `slug` VARCHAR(60) NOT NULL,
            `name` VARCHAR(100) NOT NULL,
            `title` VARCHAR(160) NOT NULL,
            `message` TEXT NOT NULL,
            `target_url` VARCHAR(512) NULL,
            `icon_url` VARCHAR(512) NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->exec("CREATE TABLE IF NOT EXISTS `push_notification_reads` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `notification_key` VARCHAR(64) NOT NULL,
            `reader_key` VARCHAR(80) NOT NULL,
            `read_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_notif_reader` (`notification_key`, `reader_key`),
            KEY `idx_reader_key` (`reader_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Seed default reusable templates if empty
        $tplCount = (int)$db->query("SELECT COUNT(*) FROM `push_templates`")->fetchColumn();
        if ($tplCount === 0) {
            $defaults = [
                ['new_temple_trip', 'New Temple Trip Available', 'New Temple Trip Available!', 'A new temple pilgrimage trip is now available. Book your seats today.', 'index.php#available-buses'],
                ['booking_confirmation', 'Booking Confirmation', 'Booking Confirmed!', 'Your temple journey booking has been successfully confirmed.', 'my-bookings.php'],
                ['upcoming_reminder', 'Upcoming Journey Reminder', 'Your Temple Journey is Coming!', 'Get ready for your upcoming temple pilgrimage.', 'my-bookings.php'],
                ['important_announcement', 'Important Announcement', 'My Kshethra Yathra Update', 'We have an important update for our devotees.', 'index.php']
            ];
            $ins = $db->prepare("INSERT IGNORE INTO `push_templates` (`slug`, `name`, `title`, `message`, `target_url`, `is_active`) VALUES (?, ?, ?, ?, ?, 1)");
            foreach ($defaults as $tpl) {
                $ins->execute($tpl);
            }
        }

        // Auto-initialize VAPID keys and cron token if missing
        $row = $db->query("SELECT `vapid_public_key`, `vapid_private_key`, `vapid_subject`, `push_cron_token` FROM `settings` WHERE id = 1 LIMIT 1")->fetch();
        if ($row) {
            $envPub = getenv('VAPID_PUBLIC_KEY') ?: '';
            $envPriv = getenv('VAPID_PRIVATE_KEY') ?: '';
            $needKeys = empty($row['vapid_public_key']) || empty($row['vapid_private_key']);
            $needToken = empty($row['push_cron_token']);

            if ($needKeys && empty($envPub) && empty($envPriv)) {
                $pair = self::generateVapidKeys();
                $cronToken = $row['push_cron_token'] ?: bin2hex(random_bytes(20));
                $subject = $row['vapid_subject'] ?: 'mailto:admin@bus.mykshethra.com';
                $db->prepare("UPDATE `settings` SET `vapid_public_key` = ?, `vapid_private_key` = ?, `vapid_subject` = ?, `push_cron_token` = ? WHERE id = 1")
                   ->execute([$pair['publicKey'], $pair['privateKey'], $subject, $cronToken]);
            } elseif ($needToken) {
                $db->prepare("UPDATE `settings` SET `push_cron_token` = ? WHERE id = 1")
                   ->execute([bin2hex(random_bytes(20))]);
            }
        }
    }

    // --- VAPID Keypair Generation & Configuration ---

    public static function generateVapidKeys() {
        $key = self::createEcKey();
        $details = openssl_pkey_get_details($key);
        if (empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            throw new RuntimeException('Failed to extract P-256 EC key components.');
        }

        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $d = str_pad($details['ec']['d'], 32, "\x00", STR_PAD_LEFT);

        $uncompressedPub = "\x04" . $x . $y; // 65 bytes
        return [
            'publicKey' => self::base64UrlEncode($uncompressedPub),
            'privateKey' => self::base64UrlEncode($d)
        ];
    }

    /**
     * Returns server-side VAPID credentials (env vars override DB).
     * NEVER pass privateKey to frontend JS.
     */
    public static function getVapidConfig() {
        self::ensureSchema();
        $db = getDB();
        $row = $db->query("SELECT `vapid_public_key`, `vapid_private_key`, `vapid_subject`, `push_cron_token` FROM `settings` WHERE id = 1 LIMIT 1")->fetch() ?: [];

        $publicKey = trim((string)(getenv('VAPID_PUBLIC_KEY') ?: ($row['vapid_public_key'] ?? '')));
        $privateKey = trim((string)(getenv('VAPID_PRIVATE_KEY') ?: ($row['vapid_private_key'] ?? '')));
        $subject = trim((string)(getenv('VAPID_SUBJECT') ?: ($row['vapid_subject'] ?? 'mailto:admin@bus.mykshethra.com')));
        $cronToken = trim((string)(getenv('PUSH_CRON_TOKEN') ?: ($row['push_cron_token'] ?? '')));

        return [
            'publicKey' => $publicKey,
            'privateKey' => $privateKey,
            'subject' => $subject ?: 'mailto:admin@bus.mykshethra.com',
            'cronToken' => $cronToken,
            'isConfigured' => self::isValidVapidKeyPair($publicKey, $privateKey)
        ];
    }

    public static function isValidVapidKeyPair($publicKeyB64, $privateKeyB64) {
        if ($publicKeyB64 === '' || $privateKeyB64 === '') {
            return false;
        }
        $pub = self::base64UrlDecode($publicKeyB64);
        $priv = self::base64UrlDecode($privateKeyB64);
        return ($pub !== false && strlen($pub) === 65 && $pub[0] === "\x04" && $priv !== false && strlen($priv) === 32);
    }

    // --- ASN.1 / PEM Conversion & Crypto Primitives ---

    private static function rawPublicKeyToPem($rawPub65) {
        if (strlen($rawPub65) !== 65 || $rawPub65[0] !== "\x04") {
            throw new InvalidArgumentException('Invalid P-256 uncompressed public key.');
        }
        $spkiHeader = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $der = $spkiHeader . $rawPub65;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function rawKeysToEcPrivatePem($rawPriv32, $rawPub65) {
        if (strlen($rawPriv32) !== 32 || strlen($rawPub65) !== 65) {
            throw new InvalidArgumentException('Invalid P-256 private or public key length.');
        }
        $der = hex2bin('30770201010420')
             . $rawPriv32
             . hex2bin('a00a06082a8648ce3d030107a144034200')
             . $rawPub65;
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    private static function derToP1363Signature($derSig) {
        $offset = 0;
        if (ord($derSig[$offset++]) !== 0x30) {
            throw new RuntimeException('Invalid ECDSA DER signature.');
        }
        $seqLen = ord($derSig[$offset++]);
        if ($seqLen & 0x80) {
            $lenBytes = $seqLen & 0x7f;
            $offset += $lenBytes;
        }

        // Read R
        if (ord($derSig[$offset++]) !== 0x02) {
            throw new RuntimeException('Invalid ECDSA DER R tag.');
        }
        $rLen = ord($derSig[$offset++]);
        $r = substr($derSig, $offset, $rLen);
        $offset += $rLen;

        // Read S
        if (ord($derSig[$offset++]) !== 0x02) {
            throw new RuntimeException('Invalid ECDSA DER S tag.');
        }
        $sLen = ord($derSig[$offset++]);
        $s = substr($derSig, $offset, $sLen);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        $r = str_pad($r, 32, "\x00", STR_PAD_LEFT);
        $s = str_pad($s, 32, "\x00", STR_PAD_LEFT);

        return $r . $s;
    }

    // --- VAPID ES256 JWT Authorization Header (RFC 8292) ---

    public static function buildVapidHeaders($endpoint, $vapidPublicKeyB64, $vapidPrivateKeyB64, $subject) {
        $parsed = parse_url($endpoint);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new InvalidArgumentException('Invalid push endpoint URL.');
        }
        $audience = $parsed['scheme'] . '://' . $parsed['host'];
        if (!empty($parsed['port'])) {
            $audience .= ':' . $parsed['port'];
        }

        $header = self::base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::base64UrlEncode(json_encode([
            'aud' => $audience,
            'exp' => time() + 43200, // 12 hours
            'sub' => $subject
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $claims;
        $rawPriv = self::base64UrlDecode($vapidPrivateKeyB64);
        $rawPub = self::base64UrlDecode($vapidPublicKeyB64);
        $pem = self::rawKeysToEcPrivatePem($rawPriv, $rawPub);

        $privKeyRes = openssl_pkey_get_private($pem);
        if (!$privKeyRes) {
            throw new RuntimeException('Unable to load VAPID private key for signing.');
        }

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privKeyRes, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('VAPID JWT signing failed.');
        }

        $p1363Sig = self::derToP1363Signature($derSig);
        $jwt = $signingInput . '.' . self::base64UrlEncode($p1363Sig);

        return [
            'Authorization: vapid t=' . $jwt . ', k=' . $vapidPublicKeyB64
        ];
    }

    // --- RFC 8291 (aes128gcm) Payload Encryption ---

    public static function encryptPayload($payloadJson, $userPublicKeyB64, $userAuthSecretB64) {
        $uaPublic = self::base64UrlDecode($userPublicKeyB64);
        $authSecret = self::base64UrlDecode($userAuthSecretB64);

        if ($uaPublic === false || strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04") {
            throw new InvalidArgumentException('Invalid subscriber p256dh key.');
        }
        if ($authSecret === false || strlen($authSecret) !== 16) {
            throw new InvalidArgumentException('Invalid subscriber auth key.');
        }

        $asKey = self::createEcKey();
        $asDetails = openssl_pkey_get_details($asKey);
        $asPublic = "\x04"
            . str_pad($asDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad($asDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $uaPem = self::rawPublicKeyToPem($uaPublic);
        $sharedSecret = @openssl_pkey_derive($uaPem, $asKey, 32);
        if ($sharedSecret === false || strlen($sharedSecret) !== 32) {
            throw new RuntimeException('ECDH key derivation failed.');
        }

        $salt = random_bytes(16);

        // RFC 8291 Section 3.3 Key Derivation
        $prkKey = hash_hmac('sha256', $sharedSecret, $authSecret, true);
        $keyInfo = "WebPush: info\x00" . $uaPublic . $asPublic . "\x01";
        $ikm = hash_hmac('sha256', $keyInfo, $prkKey, true);

        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk, true), 0, 12);

        // Pad record with delimiter byte 0x02
        $plaintext = $payloadJson . "\x02";
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('AES-128-GCM encryption failed.');
        }

        // Content-Coding Header: salt(16) || rs(4) || idlen(1) || keyid(65)
        $header = $salt . pack('N', 4096) . chr(65) . $asPublic;
        return $header . $ciphertext . $tag;
    }

    // --- Validation & Device Info Helpers ---

    public static function validateSubscriptionInput($endpoint, $p256dh, $auth) {
        $endpoint = trim((string)$endpoint);
        $p256dh = trim((string)$p256dh);
        $auth = trim((string)$auth);

        if ($endpoint === '' || strlen($endpoint) > 512) {
            return 'Invalid push subscription endpoint length.';
        }
        $parts = @parse_url($endpoint);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return 'Push endpoint must be a valid HTTPS URL.';
        }

        // Prevent SSRF to local/private IP literals
        $host = strtolower($parts['host']);
        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return 'Localhost push endpoints are not permitted.';
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $isPublicIp = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if (!$isPublicIp) {
                return 'Private network endpoints are not permitted.';
            }
        }

        $rawPub = self::base64UrlDecode($p256dh);
        if ($rawPub === false || strlen($rawPub) !== 65 || $rawPub[0] !== "\x04") {
            return 'Invalid p256dh public key format.';
        }

        $rawAuth = self::base64UrlDecode($auth);
        if ($rawAuth === false || strlen($rawAuth) !== 16) {
            return 'Invalid auth secret format.';
        }

        return null;
    }

    public static function parseUserAgentInfo($ua) {
        $ua = (string)$ua;
        $browser = 'Other';
        $platform = 'Unknown';

        if (stripos($ua, 'Edg/') !== false || stripos($ua, 'Edge/') !== false) {
            $browser = 'Edge';
        } elseif (stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false) {
            $browser = 'Opera';
        } elseif (stripos($ua, 'SamsungBrowser') !== false) {
            $browser = 'Samsung Internet';
        } elseif (stripos($ua, 'Firefox/') !== false || stripos($ua, 'FxiOS') !== false) {
            $browser = 'Firefox';
        } elseif (stripos($ua, 'Chrome/') !== false || stripos($ua, 'CriOS') !== false) {
            $browser = 'Chrome';
        } elseif (stripos($ua, 'Safari/') !== false) {
            $browser = 'Safari';
        }

        if (stripos($ua, 'Android') !== false) {
            $platform = 'Android';
        } elseif (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false || stripos($ua, 'iPod') !== false) {
            $platform = 'iOS';
        } elseif (stripos($ua, 'Windows') !== false) {
            $platform = 'Windows';
        } elseif (stripos($ua, 'Mac OS') !== false || stripos($ua, 'Macintosh') !== false) {
            $platform = 'macOS';
        } elseif (stripos($ua, 'Linux') !== false) {
            $platform = 'Linux';
        }

        return [
            'browser' => $browser,
            'platform' => $platform,
            'device_info' => substr(trim($ua), 0, 240)
        ];
    }

    // --- Subscription CRUD ---

    public static function saveSubscription($endpoint, $p256dh, $auth, $userId = null, $userAgent = '') {
        self::ensureSchema();
        $err = self::validateSubscriptionInput($endpoint, $p256dh, $auth);
        if ($err !== null) {
            return ['success' => false, 'message' => $err];
        }

        $db = getDB();
        $endpointHash = hash('sha256', $endpoint);
        $uaInfo = self::parseUserAgentInfo($userAgent);
        $userId = ($userId !== null && (int)$userId > 0) ? (int)$userId : null;

        $existingStmt = $db->prepare("SELECT `id`, `user_id` FROM `push_subscriptions` WHERE `endpoint_hash` = ? LIMIT 1");
        $existingStmt->execute([$endpointHash]);
        $existing = $existingStmt->fetch();

        if ($existing) {
            $finalUserId = $userId ?? ($existing['user_id'] ? (int)$existing['user_id'] : null);
            $upd = $db->prepare("
                UPDATE `push_subscriptions`
                SET `endpoint` = ?, `p256dh_key` = ?, `auth_key` = ?,
                    `user_id` = ?, `device_info` = ?, `browser_name` = ?, `platform` = ?,
                    `is_active` = 1, `subscribed_at` = NOW()
                WHERE `id` = ?
            ");
            $upd->execute([
                $endpoint, $p256dh, $auth,
                $finalUserId, $uaInfo['device_info'], $uaInfo['browser'], $uaInfo['platform'],
                $existing['id']
            ]);
            return ['success' => true, 'subscription_id' => (int)$existing['id'], 'updated' => true];
        }

        $ins = $db->prepare("
            INSERT INTO `push_subscriptions`
            (`user_id`, `endpoint`, `endpoint_hash`, `p256dh_key`, `auth_key`, `device_info`, `browser_name`, `platform`, `is_active`, `subscribed_at`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW())
        ");
        $ins->execute([
            $userId, $endpoint, $endpointHash, $p256dh, $auth,
            $uaInfo['device_info'], $uaInfo['browser'], $uaInfo['platform']
        ]);

        return ['success' => true, 'subscription_id' => (int)$db->lastInsertId(), 'updated' => false];
    }

    public static function deactivateSubscriptionByEndpoint($endpoint) {
        self::ensureSchema();
        $endpoint = trim((string)$endpoint);
        if ($endpoint === '') {
            return false;
        }
        $db = getDB();
        $hash = hash('sha256', $endpoint);
        $stmt = $db->prepare("UPDATE `push_subscriptions` SET `is_active` = 0 WHERE `endpoint_hash` = ?");
        $stmt->execute([$hash]);
        return $stmt->rowCount() > 0;
    }

    // --- Sending & Batch Processing ---

    private static function fetchAudienceSubscriptions($audienceType, $selectedUserIds = [], $testSubscriptionId = null) {
        $db = getDB();

        if ($testSubscriptionId !== null && (int)$testSubscriptionId > 0) {
            $stmt = $db->prepare("SELECT * FROM `push_subscriptions` WHERE `id` = ? AND `is_active` = 1");
            $stmt->execute([(int)$testSubscriptionId]);
            return $stmt->fetchAll();
        }

        switch ($audienceType) {
            case 'registered':
                return $db->query("SELECT * FROM `push_subscriptions` WHERE `is_active` = 1 AND `user_id` IS NOT NULL ORDER BY id DESC")->fetchAll();
            case 'guest':
                return $db->query("SELECT * FROM `push_subscriptions` WHERE `is_active` = 1 AND `user_id` IS NULL ORDER BY id DESC")->fetchAll();
            case 'selected':
                $ids = array_values(array_unique(array_filter(array_map('intval', $selectedUserIds))));
                if (empty($ids)) {
                    return [];
                }
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $db->prepare("SELECT * FROM `push_subscriptions` WHERE `is_active` = 1 AND `user_id` IN ({$ph}) ORDER BY id DESC");
                $stmt->execute($ids);
                return $stmt->fetchAll();
            case 'all':
            default:
                return $db->query("SELECT * FROM `push_subscriptions` WHERE `is_active` = 1 ORDER BY id DESC")->fetchAll();
        }
    }

    private static function sendCurlMultiBatch($subscriptions, $payloadArray, $vapid) {
        $mh = curl_multi_init();
        $handles = [];
        $results = [];

        foreach ($subscriptions as $sub) {
            $subId = (int)$sub['id'];
            try {
                $subPayload = $payloadArray;
                $subPayload['subscription_id'] = $subId;
                $jsonPayload = json_encode($subPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                $encryptedBody = self::encryptPayload($jsonPayload, $sub['p256dh_key'], $sub['auth_key']);
                $vapidHeaders = self::buildVapidHeaders($sub['endpoint'], $vapid['publicKey'], $vapid['privateKey'], $vapid['subject']);

                $headers = array_merge($vapidHeaders, [
                    'Content-Type: application/octet-stream',
                    'Content-Encoding: aes128gcm',
                    'TTL: 86400',
                    'Urgency: normal',
                    'Content-Length: ' . strlen($encryptedBody)
                ]);

                $ch = curl_init($sub['endpoint']);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $encryptedBody);
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);

                curl_multi_add_handle($mh, $ch);
                $handles[$subId] = $ch;
            } catch (Throwable $e) {
                $results[$subId] = [
                    'http_status' => 0,
                    'status' => 'failed',
                    'error' => substr($e->getMessage(), 0, 250)
                ];
            }
        }

        if (!empty($handles)) {
            $active = null;
            do {
                $mrc = curl_multi_exec($mh, $active);
                if ($mrc === CURLM_CALL_MULTI_PERFORM) {
                    continue;
                }
                if ($active) {
                    curl_multi_select($mh, 0.5);
                }
            } while ($active && $mrc === CURLM_OK);

            foreach ($handles as $subId => $ch) {
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = curl_error($ch);
                $body = (string)curl_multi_getcontent($ch);

                if ($curlErr) {
                    $results[$subId] = [
                        'http_status' => 0,
                        'status' => 'failed',
                        'error' => substr('cURL error: ' . $curlErr, 0, 250),
                        'retryable' => true
                    ];
                } elseif (in_array($httpCode, [200, 201, 202], true)) {
                    $results[$subId] = [
                        'http_status' => $httpCode,
                        'status' => 'accepted',
                        'error' => null,
                        'retryable' => false
                    ];
                } elseif (in_array($httpCode, [404, 410], true)) {
                    $results[$subId] = [
                        'http_status' => $httpCode,
                        'status' => 'expired',
                        'error' => 'Subscription expired or unsubscribed (HTTP ' . $httpCode . ')',
                        'retryable' => false
                    ];
                } else {
                    $isRetryable = ($httpCode === 429 || $httpCode >= 500);
                    $results[$subId] = [
                        'http_status' => $httpCode,
                        'status' => 'failed',
                        'error' => substr('Push service HTTP ' . $httpCode . ($body ? ': ' . trim($body) : ''), 0, 250),
                        'retryable' => $isRetryable
                    ];
                }

                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
        }

        curl_multi_close($mh);
        return $results;
    }

    /**
     * Dispatch a notification record (either immediate, test, or due scheduled)
     */
    public static function dispatchNotificationRecord($notificationId, $testSubscriptionId = null) {
        self::ensureSchema();
        $db = getDB();

        $vapid = self::getVapidConfig();
        if (!$vapid['isConfigured']) {
            $db->prepare("UPDATE `push_notifications` SET `status` = 'failed', `error_summary` = 'VAPID keys are not configured.' WHERE `id` = ?")
               ->execute([$notificationId]);
            return ['success' => false, 'message' => 'VAPID keys are not configured on the server.'];
        }

        $stmt = $db->prepare("SELECT * FROM `push_notifications` WHERE `id` = ? LIMIT 1");
        $stmt->execute([$notificationId]);
        $notif = $stmt->fetch();
        if (!$notif) {
            return ['success' => false, 'message' => 'Notification record not found.'];
        }

        $selectedIds = [];
        if (!empty($notif['selected_user_ids'])) {
            $decoded = json_decode($notif['selected_user_ids'], true);
            if (is_array($decoded)) {
                $selectedIds = $decoded;
            }
        }

        $subscriptions = self::fetchAudienceSubscriptions($notif['audience_type'], $selectedIds, $testSubscriptionId);
        $totalTargeted = count($subscriptions);

        if ($totalTargeted === 0) {
            if ($notif['send_mode'] === 'test') {
                $db->prepare("UPDATE `push_notifications` SET `status` = 'failed', `total_targeted` = 0, `error_summary` = 'No active subscriber found for test device.', `sent_at` = NOW() WHERE `id` = ?")
                   ->execute([$notificationId]);
                return ['success' => false, 'message' => 'No active subscriber found for the selected test device.'];
            }

            $db->prepare("UPDATE `push_notifications` SET `status` = 'sent', `total_targeted` = 0, `accepted_count` = 0, `failed_count` = 0, `error_summary` = 'Delivered to Header Notification Bell (0 active browser push subscriptions matched).', `sent_at` = NOW() WHERE `id` = ?")
               ->execute([$notificationId]);
            return [
                'success' => true,
                'in_app_only' => true,
                'notification_id' => (int)$notificationId,
                'status' => 'sent',
                'total_targeted' => 0,
                'accepted_count' => 0,
                'failed_count' => 0,
                'expired_deactivated' => 0
            ];
        }

        $defaultIcon = BASE_URL . '/' . ltrim(APP_LOGO, '/');
        $icon = !empty($notif['icon_url']) ? $notif['icon_url'] : $defaultIcon;
        if (!preg_match('#^https?://#i', $icon) && !str_starts_with($icon, '/')) {
            $icon = BASE_URL . '/' . ltrim($icon, '/');
        }

        $image = !empty($notif['image_url']) ? $notif['image_url'] : '';
        if ($image !== '' && !preg_match('#^https?://#i', $image) && !str_starts_with($image, '/')) {
            $image = BASE_URL . '/' . ltrim($image, '/');
        }

        $targetUrl = sanitizeTargetUrl($notif['target_url'] ?: 'index.php', 'index.php');
        if (!preg_match('#^https?://#i', $targetUrl) && !str_starts_with($targetUrl, '/')) {
            $targetUrl = BASE_URL . '/' . ltrim($targetUrl, '/');
        }

        $payloadArray = [
            'notification_id' => (int)$notif['id'],
            'title' => $notif['title'],
            'body' => $notif['message'],
            'icon' => $icon,
            'badge' => $defaultIcon,
            'image' => $image !== '' ? $image : null,
            'sound' => BASE_URL . '/assets/audio/notification-bell.mp3',
            'url' => $targetUrl,
            'track_click_url' => BASE_URL . '/api/push/track_click.php'
        ];

        $acceptedCount = 0;
        $failedCount = 0;
        $expiredSubIds = [];
        $activeSubIds = [];
        $errorsSample = [];

        $logStmt = $db->prepare("
            INSERT INTO `push_notification_deliveries` (`notification_id`, `subscription_id`, `status`, `http_status`, `error_message`, `created_at`)
            VALUES (?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE `status` = VALUES(`status`), `http_status` = VALUES(`http_status`), `error_message` = VALUES(`error_message`)
        ");

        $chunks = array_chunk($subscriptions, 25);
        foreach ($chunks as $batch) {
            $batchResults = self::sendCurlMultiBatch($batch, $payloadArray, $vapid);

            // Retry transient failures once
            $retrySubs = [];
            foreach ($batch as $sub) {
                $sid = (int)$sub['id'];
                if (!empty($batchResults[$sid]['retryable'])) {
                    $retrySubs[] = $sub;
                }
            }
            if (!empty($retrySubs)) {
                usleep(250000); // 250ms backoff
                $retryResults = self::sendCurlMultiBatch($retrySubs, $payloadArray, $vapid);
                foreach ($retryResults as $sid => $r) {
                    $batchResults[$sid] = $r;
                }
            }

            foreach ($batch as $sub) {
                $sid = (int)$sub['id'];
                $res = $batchResults[$sid] ?? ['status' => 'failed', 'http_status' => 0, 'error' => 'Unknown dispatch failure'];
                $logStmt->execute([$notificationId, $sid, $res['status'], $res['http_status'], $res['error']]);

                if ($res['status'] === 'accepted') {
                    $acceptedCount++;
                    $activeSubIds[] = $sid;
                } else {
                    $failedCount++;
                    if ($res['status'] === 'expired') {
                        $expiredSubIds[] = $sid;
                    }
                    if (!empty($res['error']) && count($errorsSample) < 5) {
                        $errorsSample[] = 'Sub#' . $sid . ': ' . $res['error'];
                    }
                }
            }
        }

        // Automatically deactivate expired/invalid subscriptions (HTTP 404/410)
        if (!empty($expiredSubIds)) {
            $ph = implode(',', array_fill(0, count($expiredSubIds), '?'));
            $db->prepare("UPDATE `push_subscriptions` SET `is_active` = 0 WHERE `id` IN ({$ph})")->execute($expiredSubIds);
        }

        // Update last_used_at for accepted subscriptions
        if (!empty($activeSubIds)) {
            $ph = implode(',', array_fill(0, count($activeSubIds), '?'));
            $db->prepare("UPDATE `push_subscriptions` SET `last_used_at` = NOW() WHERE `id` IN ({$ph})")->execute($activeSubIds);
        }

        $finalStatus = 'sent';
        if ($acceptedCount === 0 && $failedCount > 0) {
            $finalStatus = 'failed';
        } elseif ($acceptedCount > 0 && $failedCount > 0) {
            $finalStatus = 'partial';
        }

        $db->prepare("
            UPDATE `push_notifications`
            SET `status` = ?, `sent_at` = NOW(), `total_targeted` = ?, `accepted_count` = ?, `failed_count` = ?, `error_summary` = ?
            WHERE `id` = ?
        ")->execute([
            $finalStatus,
            $totalTargeted,
            $acceptedCount,
            $failedCount,
            !empty($errorsSample) ? implode(' | ', $errorsSample) : null,
            $notificationId
        ]);

        return [
            'success' => ($acceptedCount > 0),
            'notification_id' => (int)$notificationId,
            'status' => $finalStatus,
            'total_targeted' => $totalTargeted,
            'accepted_count' => $acceptedCount,
            'failed_count' => $failedCount,
            'expired_deactivated' => count($expiredSubIds)
        ];
    }

    /**
     * Create and either send immediately or schedule a notification
     */
    public static function createAndProcessNotification($params) {
        self::ensureSchema();
        $db = getDB();

        $title = trim((string)($params['title'] ?? ''));
        $message = trim((string)($params['message'] ?? ''));
        $imageUrl = trim((string)($params['image_url'] ?? ''));
        $iconUrl = trim((string)($params['icon_url'] ?? ''));
        $targetUrl = sanitizeTargetUrl($params['target_url'] ?? 'index.php', 'index.php');
        $audienceType = in_array($params['audience_type'] ?? '', ['all', 'registered', 'guest', 'selected'], true)
            ? $params['audience_type'] : 'all';
        $selectedUserIds = $params['selected_user_ids'] ?? [];
        $sendMode = in_array($params['send_mode'] ?? '', ['immediate', 'scheduled', 'test'], true)
            ? $params['send_mode'] : 'immediate';
        $scheduledAt = !empty($params['scheduled_at']) ? $params['scheduled_at'] : null;
        $idempotencyKey = !empty($params['idempotency_key']) ? substr(trim((string)$params['idempotency_key']), 0, 64) : bin2hex(random_bytes(16));
        $adminId = isset($params['admin_id']) ? (int)$params['admin_id'] : null;
        $testSubId = isset($params['test_subscription_id']) ? (int)$params['test_subscription_id'] : null;

        if ($title === '' || $message === '') {
            return ['success' => false, 'message' => 'Notification Title and Message are required.'];
        }

        // Prevent duplicate notification submission via idempotency key
        $dupStmt = $db->prepare("SELECT `id`, `status` FROM `push_notifications` WHERE `idempotency_key` = ? LIMIT 1");
        $dupStmt->execute([$idempotencyKey]);
        if ($dup = $dupStmt->fetch()) {
            return ['success' => false, 'message' => 'Duplicate send prevented (Campaign #' . $dup['id'] . ' already processed).'];
        }

        // Rate limit: max 15 immediate/test sends per 60 seconds
        if ($sendMode !== 'scheduled') {
            $recentCount = (int)$db->query("SELECT COUNT(*) FROM `push_notifications` WHERE `created_at` >= (NOW() - INTERVAL 1 MINUTE) AND `send_mode` != 'scheduled'")->fetchColumn();
            if ($recentCount >= 15) {
                return ['success' => false, 'message' => 'Rate limit reached: Please wait a moment before sending another notification.'];
            }
        }

        if ($sendMode === 'scheduled') {
            if (empty($scheduledAt) || strtotime($scheduledAt) === false) {
                return ['success' => false, 'message' => 'Valid schedule date and time are required.'];
            }
            if (strtotime($scheduledAt) <= time() - 60) {
                return ['success' => false, 'message' => 'Scheduled date & time must be in the future.'];
            }
        }

        if ($audienceType === 'selected' && empty($selectedUserIds) && $sendMode !== 'test') {
            return ['success' => false, 'message' => 'Please select at least one registered user for Selected Users audience.'];
        }

        $selectedJson = ($audienceType === 'selected' && !empty($selectedUserIds))
            ? json_encode(array_values(array_unique(array_map('intval', $selectedUserIds))))
            : null;

        $initialStatus = ($sendMode === 'scheduled') ? 'pending' : 'processing';

        $ins = $db->prepare("
            INSERT INTO `push_notifications`
            (`title`, `message`, `image_url`, `icon_url`, `target_url`, `audience_type`, `selected_user_ids`, `send_mode`, `status`, `scheduled_at`, `idempotency_key`, `created_by_admin_id`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $ins->execute([
            $title,
            $message,
            $imageUrl !== '' ? $imageUrl : null,
            $iconUrl !== '' ? $iconUrl : null,
            $targetUrl !== '' ? $targetUrl : null,
            $audienceType,
            $selectedJson,
            $sendMode,
            $initialStatus,
            $scheduledAt,
            $idempotencyKey,
            $adminId
        ]);
        $notificationId = (int)$db->lastInsertId();

        if ($sendMode === 'scheduled') {
            return [
                'success' => true,
                'scheduled' => true,
                'notification_id' => $notificationId,
                'message' => 'Notification scheduled for ' . date('d M Y, h:i A', strtotime($scheduledAt)) . '.'
            ];
        }

        return self::dispatchNotificationRecord($notificationId, $testSubId);
    }

    /**
     * Run due scheduled notifications atomically (safe for cron concurrency)
     */
    public static function runDueScheduledNotifications() {
        self::ensureSchema();
        $db = getDB();

        $dueIds = $db->query("
            SELECT `id`
            FROM `push_notifications`
            WHERE `status` = 'pending' AND `send_mode` = 'scheduled' AND `scheduled_at` <= NOW()
            ORDER BY `scheduled_at` ASC
            LIMIT 20
        ")->fetchAll(PDO::FETCH_COLUMN);

        $processed = [];
        $lockStmt = $db->prepare("UPDATE `push_notifications` SET `status` = 'processing' WHERE `id` = ? AND `status` = 'pending'");

        foreach ($dueIds as $id) {
            $lockStmt->execute([$id]);
            if ($lockStmt->rowCount() === 1) {
                $processed[] = self::dispatchNotificationRecord((int)$id);
            }
        }

        return $processed;
    }

    public static function recordClick($notificationId, $subscriptionId = null) {
        self::ensureSchema();
        $db = getDB();
        $notificationId = (int)$notificationId;
        if ($notificationId <= 0) {
            return false;
        }

        if ($subscriptionId !== null && (int)$subscriptionId > 0) {
            $stmt = $db->prepare("UPDATE `push_notification_deliveries` SET `clicked_at` = NOW() WHERE `notification_id` = ? AND `subscription_id` = ? AND `clicked_at` IS NULL");
            $stmt->execute([$notificationId, (int)$subscriptionId]);
            if ($stmt->rowCount() > 0) {
                $db->prepare("UPDATE `push_notifications` SET `click_count` = `click_count` + 1 WHERE `id` = ?")->execute([$notificationId]);
            }
        } else {
            $db->prepare("UPDATE `push_notifications` SET `click_count` = `click_count` + 1 WHERE `id` = ?")->execute([$notificationId]);
        }

        return true;
    }

    /**
     * Fetch header bell notifications tailored strictly to the respective customer or guest visitor.
     */
    public static function getUserHeaderNotifications($customer = null, $subscriptionEndpoint = '', $readerKey = '', $limit = 15) {
        self::ensureSchema();
        $db = getDB();
        $userId = ($customer && !empty($customer['id'])) ? (int)$customer['id'] : null;
        $userPhone = ($customer && !empty($customer['phone'])) ? trim((string)$customer['phone']) : '';

        $subId = null;
        $subEndpoint = trim((string)$subscriptionEndpoint);
        if ($subEndpoint !== '') {
            $subStmt = $db->prepare("SELECT `id`, `user_id` FROM `push_subscriptions` WHERE `endpoint_hash` = ? LIMIT 1");
            $subStmt->execute([hash('sha256', $subEndpoint)]);
            $subRow = $subStmt->fetch();
            if ($subRow) {
                $subId = (int)$subRow['id'];
            }
        }

        // Pull recent dispatched campaigns (sent/partial)
        $candidates = $db->query("
            SELECT `id`, `title`, `message`, `image_url`, `target_url`, `audience_type`, `selected_user_ids`, `send_mode`, `status`,
                   COALESCE(`sent_at`, `created_at`) AS `display_at`
            FROM `push_notifications`
            WHERE `status` IN ('sent', 'partial')
            ORDER BY `id` DESC
            LIMIT 60
        ")->fetchAll();

        // Lookup any test notification deliveries matching this user/subscription
        $testDeliveriesMap = [];
        if ($userId !== null || $subId !== null) {
            $tWhere = [];
            $tParams = [];
            if ($subId !== null) {
                $tWhere[] = "d.subscription_id = ?";
                $tParams[] = $subId;
            }
            if ($userId !== null) {
                $tWhere[] = "s.user_id = ?";
                $tParams[] = $userId;
            }
            $tStmt = $db->prepare("
                SELECT DISTINCT d.notification_id, d.subscription_id
                FROM `push_notification_deliveries` d
                INNER JOIN `push_subscriptions` s ON d.subscription_id = s.id
                WHERE " . implode(' OR ', $tWhere) . "
            ");
            $tStmt->execute($tParams);
            foreach ($tStmt->fetchAll() as $td) {
                $testDeliveriesMap[(int)$td['notification_id']] = (int)$td['subscription_id'];
            }
        }

        $items = [];
        foreach ($candidates as $row) {
            $nid = (int)$row['id'];
            $isForUser = false;

            if ($row['send_mode'] === 'test') {
                $isForUser = isset($testDeliveriesMap[$nid]);
            } else {
                switch ($row['audience_type']) {
                    case 'all':
                        $isForUser = true;
                        break;
                    case 'registered':
                        $isForUser = ($userId !== null);
                        break;
                    case 'guest':
                        $isForUser = ($userId === null);
                        break;
                    case 'selected':
                        if ($userId !== null && !empty($row['selected_user_ids'])) {
                            $sel = json_decode($row['selected_user_ids'], true);
                            $isForUser = is_array($sel) && in_array($userId, array_map('intval', $sel), true);
                        }
                        break;
                }
            }

            if (!$isForUser) {
                continue;
            }

            $targetUrl = sanitizeTargetUrl($row['target_url'] ?: 'index.php', 'index.php');
            if (!preg_match('#^https?://#i', $targetUrl) && !str_starts_with($targetUrl, '/')) {
                $targetUrl = BASE_URL . '/' . ltrim($targetUrl, '/');
            }

            $image = trim((string)($row['image_url'] ?? ''));
            if ($image !== '' && !preg_match('#^https?://#i', $image) && !str_starts_with($image, '/')) {
                $image = BASE_URL . '/' . ltrim($image, '/');
            }

            $items[] = [
                'notification_key' => 'push_' . $nid,
                'notification_id' => $nid,
                'subscription_id' => $testDeliveriesMap[$nid] ?? $subId,
                'source' => 'push',
                'badge_label' => ($row['send_mode'] === 'test' ? 'Test Alert' : ($row['audience_type'] === 'selected' ? 'Personal' : 'Announcement')),
                'title' => $row['title'],
                'message' => $row['message'],
                'image_url' => $image !== '' ? $image : null,
                'target_url' => $targetUrl,
                'created_at' => $row['display_at'],
                'timestamp' => strtotime($row['display_at']) ?: time()
            ];
        }

        // Also include personal booking/trip updates (excluding OTP codes) for the logged-in customer ONLY
        if ($userId !== null && $userPhone !== '') {
            $logStmt = $db->prepare("
                SELECT `id`, `channel`, `event_type`, `message`, `created_at`
                FROM `notification_logs`
                WHERE `recipient_type` = 'customer' AND `recipient_phone` = ? AND `event_type` != 'otp'
                ORDER BY `id` DESC
                LIMIT 10
            ");
            $logStmt->execute([$userPhone]);
            $seenHashes = [];
            foreach ($logStmt->fetchAll() as $lrow) {
                $dedupKey = $lrow['event_type'] . '|' . date('Y-m-d H:i', strtotime($lrow['created_at'])) . '|' . md5($lrow['message']);
                if (isset($seenHashes[$dedupKey])) {
                    continue;
                }
                $seenHashes[$dedupKey] = true;

                $eventTitleMap = [
                    'booking_confirmation' => 'Booking Confirmed',
                    'booking_cancelled' => 'Booking Cancelled',
                    'trip_reminder' => 'Upcoming Yatra Reminder'
                ];
                $friendlyTitle = $eventTitleMap[$lrow['event_type']] ?? ucwords(str_replace('_', ' ', $lrow['event_type']));

                $items[] = [
                    'notification_key' => 'log_' . (int)$lrow['id'],
                    'notification_id' => null,
                    'subscription_id' => null,
                    'source' => 'booking',
                    'badge_label' => 'Booking Alert',
                    'title' => $friendlyTitle,
                    'message' => $lrow['message'],
                    'image_url' => null,
                    'target_url' => BASE_URL . '/my-bookings.php',
                    'created_at' => $lrow['created_at'],
                    'timestamp' => strtotime($lrow['created_at']) ?: time()
                ];
            }
        }

        usort($items, fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);
        $items = array_slice($items, 0, max(1, (int)$limit));

        // Resolve read state for this respective reader
        $readMap = [];
        if ($readerKey !== '' && !empty($items)) {
            $keys = array_column($items, 'notification_key');
            $ph = implode(',', array_fill(0, count($keys), '?'));
            $rStmt = $db->prepare("SELECT `notification_key` FROM `push_notification_reads` WHERE `reader_key` = ? AND `notification_key` IN ({$ph})");
            $rStmt->execute(array_merge([$readerKey], $keys));
            foreach ($rStmt->fetchAll(PDO::FETCH_COLUMN) as $rk) {
                $readMap[$rk] = true;
            }
        }

        $unreadCount = 0;
        foreach ($items as &$item) {
            $isRead = isset($readMap[$item['notification_key']]);
            $item['is_read'] = $isRead;
            $item['formatted_date'] = date('d M Y, h:i A', $item['timestamp']);
            unset($item['timestamp']);
            if (!$isRead) {
                $unreadCount++;
            }
        }

        return [
            'notifications' => $items,
            'unread_count' => $unreadCount
        ];
    }

    public static function markHeaderNotificationsRead($readerKey, $notificationKeys = []) {
        self::ensureSchema();
        $readerKey = substr(trim((string)$readerKey), 0, 80);
        if ($readerKey === '' || empty($notificationKeys) || !is_array($notificationKeys)) {
            return 0;
        }

        $db = getDB();
        $stmt = $db->prepare("INSERT IGNORE INTO `push_notification_reads` (`notification_key`, `reader_key`, `read_at`) VALUES (?, ?, NOW())");
        $count = 0;
        foreach ($notificationKeys as $k) {
            $cleanKey = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$k), 0, 64);
            if ($cleanKey !== '') {
                $stmt->execute([$cleanKey, $readerKey]);
                $count += $stmt->rowCount();
            }
        }
        return $count;
    }
}
