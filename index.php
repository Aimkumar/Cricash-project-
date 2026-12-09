<?php
session_start();

// 1. CORS HEADERS (External Frontend Endpoint Access)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
header("Access-Control-Allow-Origin: " . ($origin ?: '*'));
header("Access-Control-Allow-Credentials: true");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Vary: Origin");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// 2. DATABASE CONNECTION (TiDB Cloud + SSL/TLS)
$host    = getenv('DB_HOST') ?: 'localhost';
$port    = getenv('DB_PORT') ?: 4000;
$db      = getenv('DB_NAME') ?: 'test';
$user    = getenv('DB_USER') ?: 'root';
$pass    = getenv('DB_PASS') ?: '';
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;port=$port;dbname=$db;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
    PDO::MYSQL_ATTR_SSL_CA       => '/etc/ssl/certs/ca-certificates.crt',
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
    $errMsg = "Connection failed: " . $e->getMessage();
    if (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $errMsg], JSON_UNESCAPED_UNICODE);
        exit;
    }
    die("Connection failed: " . htmlspecialchars($errMsg));
}

// 3. INPUT PARSING (JSON + Form POST/GET)
$rawInput  = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true);
if (!is_array($jsonInput)) {
    $jsonInput = [];
}

$inputData = array_merge($_GET, $_POST, $jsonInput);
$action    = (string)($inputData['action'] ?? '');
$wantsJson = (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false)
          || (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
          || (($inputData['format'] ?? '') === 'json');

$availableGames = [
    'cricket_bet'  => ['label' => '🏏 Cricket Bet', 'multiplier' => 2.0],
    'dragon_tiger' => ['label' => '🐉 Dragon Tiger', 'multiplier' => 2.0],
];

function respondApi(bool $ok, string $message, array $extra = [], int $statusCode = 200): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge([
        'ok'      => $ok,
        'message' => $message,
    ], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

function hasApiTokenColumn(PDO $pdo): bool {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'api_token'");
        $cached = (bool)$stmt->fetch();
    } catch (\Throwable $e) {
        $cached = false;
    }
    return $cached;
}

function getBearerToken(): string {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';
    if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
        return trim($matches[1]);
    }
    return '';
}

function resolveAuthenticatedUserId(PDO $pdo, array $inputData): int {
    $bearer = getBearerToken();
    if ($bearer !== '' && hasApiTokenColumn($pdo)) {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE api_token = ? LIMIT 1");
        $stmt->execute([$bearer]);
        $row = $stmt->fetch();
        if ($row) {
            return (int)$row['id'];
        }
    }

    if (!empty($inputData['token']) && hasApiTokenColumn($pdo)) {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE api_token = ? LIMIT 1");
        $stmt->execute([trim((string)$inputData['token'])]);
        $row = $stmt->fetch();
        if ($row) {
            return (int)$row['id'];
        }
    }

    if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0) {
        return (int)$_SESSION['user_id'];
    }

    return 0;
}

$message    = "";
$apiPayload = [];
$apiOk      = false;

// 4. LOGOUT LOGIC
if (isset($_GET['logout']) || $action === 'logout') {
    $uid = resolveAuthenticatedUserId($pdo, $inputData);
    if ($uid > 0 && hasApiTokenColumn($pdo) && $action === 'logout') {
        $stmt = $pdo->prepare("UPDATE users SET api_token = NULL WHERE id = ?");
        $stmt->execute([$uid]);
    }
    $_SESSION = [];
    session_destroy();

    if ($wantsJson || $action === 'logout') {
        respondApi(true, "लॉगआउट सफल रहा।");
    }
    header("Location: " . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// 5. LOGIN LOGIC (Username + Password verify -> DB user + balance + token)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'login') {
    $username = trim((string)($inputData['username'] ?? ''));
    $password = (string)($inputData['password'] ?? '');

    if ($username !== '' && $password !== '') {
        $hasTokenCol = hasApiTokenColumn($pdo);
        $stmt = $pdo->prepare("SELECT id, username, password, balance FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $userData = $stmt->fetch();

        if ($userData && password_verify($password, $userData['password'])) {
            session_regenerate_id(true);
            $userId = (int)$userData['id'];
            $_SESSION['user_id'] = $userId;

            $token = null;
            if ($hasTokenCol) {
                $token = bin2hex(random_bytes(32));
                $upd = $pdo->prepare("UPDATE users SET api_token = ? WHERE id = ?");
                $upd->execute([$token, $userId]);
            }

            $apiOk = true;
            $message = "लॉगिन सफल रहा।";
            $apiPayload = [
                'user' => [
                    'id'       => $userId,
                    'username' => $userData['username'],
                    'balance'  => round((float)$userData['balance'], 2),
                ],
                'token' => $token,
            ];

            if ($wantsJson) {
                respondApi(true, $message, $apiPayload);
            }
            header("Location: " . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        } else {
            $message = "गलत यूज़रनेम या पासवर्ड!";
            if ($wantsJson) {
                respondApi(false, $message, [], 401);
            }
        }
    } else {
        $message = "कृपया सभी फील्ड भरें!";
        if ($wantsJson) {
            respondApi(false, $message, [], 400);
        }
    }
}

// 6. BALANCE / AUTHORISED USER INFO ENDPOINT
if ($action === 'balance' || $action === 'me') {
    $userId = resolveAuthenticatedUserId($pdo, $inputData);
    if ($userId <= 0) {
        respondApi(false, "पहले लॉगिन करें या वैध टोकन भेजें!", [], 401);
    }
    $stmt = $pdo->prepare("SELECT id, username, balance FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $u = $stmt->fetch();
    if (!$u) {
        respondApi(false, "यूज़र नहीं मिला!", [], 404);
    }
    respondApi(true, "यूज़र डेटा और बैलेंस प्राप्त हुआ।", [
        'user' => [
            'id'       => (int)$u['id'],
            'username' => $u['username'],
            'balance'  => round((float)$u['balance'], 2),
        ],
        'games' => $availableGames,
    ]);
}

// 7. GAME PLAY / BETTING LOGIC (Any frontend game + PDO Transaction + FOR UPDATE)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'play_game') {
    $userId = resolveAuthenticatedUserId($pdo, $inputData);
    if ($userId <= 0) {
        if ($wantsJson) {
            respondApi(false, "पहले लॉगिन करें या वैध टोकन भेजें!", [], 401);
        }
        die("पहले लॉगिन करें!");
    }

    $betAmount  = round(floatval($inputData['bet_amount'] ?? 0), 2);
    $rawGameKey = strtolower(trim((string)($inputData['game_type'] ?? ($inputData['game'] ?? 'cricket_bet'))));
    $safeGameKey = preg_replace('/[^a-z0-9_-]/', '', $rawGameKey);
    if ($safeGameKey === '') {
        $safeGameKey = 'cricket_bet';
    }

    $gameResult = strtolower(trim((string)($inputData['game_result'] ?? ($inputData['result'] ?? ''))));

    if (isset($availableGames[$safeGameKey])) {
        $gameName   = $availableGames[$safeGameKey]['label'];
        $multiplier = (float)$availableGames[$safeGameKey]['multiplier'];
    } else {
        $gameName   = "🎮 " . ucwords(str_replace(['_', '-'], ' ', $safeGameKey));
        $multiplier = isset($inputData['multiplier']) && is_numeric($inputData['multiplier']) && (float)$inputData['multiplier'] > 0
            ? min(10.0, round((float)$inputData['multiplier'], 2))
            : 2.0;
    }

    if ($betAmount <= 0) {
        $message = "कृपया सही राशि दर्ज करें!";
        if ($wantsJson) {
            respondApi(false, $message, [], 400);
        }
    } elseif ($gameResult !== 'win' && $gameResult !== 'loss') {
        $message = "अमान्य गेम परिणाम! ('win' या 'loss' भेजें)";
        if ($wantsJson) {
            respondApi(false, $message, [], 400);
        }
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$userId]);
            $user = $stmt->fetch();

            if (!$user) {
                throw new Exception("यूज़र नहीं मिला!");
            }

            $currentBalance = round((float)$user['balance'], 2);

            if ($currentBalance < $betAmount) {
                throw new Exception("गेम खेलने के लिए पर्याप्त बैलेंस नहीं है!");
            }

            $payoutAmount = 0.00;
            if ($gameResult === 'loss') {
                $newBalance = round($currentBalance - $betAmount, 2);
                $stmt = $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?");
                $stmt->execute([$newBalance, $userId]);
                $message = "$gameName में आप हार गए! ₹" . number_format($betAmount, 2) . " कट गए।";
            } else {
                $payoutAmount = round($betAmount * $multiplier, 2);
                $newBalance   = round($currentBalance + $payoutAmount, 2);
                $stmt = $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?");
                $stmt->execute([$newBalance, $userId]);
                $message = "$gameName में बधाई हो! आप जीत गए और ₹" . number_format($payoutAmount, 2) . " मिल गए!";
            }

            $pdo->commit();
            $apiOk = true;
            $apiPayload = [
                'game'          => $safeGameKey,
                'result'        => $gameResult,
                'bet_amount'    => $betAmount,
                'payout_amount' => $payoutAmount,
                'balance'       => $newBalance,
            ];
            if ($wantsJson) {
                respondApi(true, $message, $apiPayload);
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = "गेम त्रुटि: " . $e->getMessage();
            if ($wantsJson) {
                respondApi(false, $message, [], 400);
            }
        }
    }
}

// 8. WITHDRAWAL LOGIC (PDO Transaction + FOR UPDATE, Min ₹100)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'withdraw') {
    $userId = resolveAuthenticatedUserId($pdo, $inputData);
    if ($userId <= 0) {
        if ($wantsJson) {
            respondApi(false, "पहले लॉगिन करें या वैध टोकन भेजें!", [], 401);
        }
        die("पहले लॉगिन करें!");
    }

    $withdrawAmount = round(floatval($inputData['withdraw_amount'] ?? ($inputData['amount'] ?? 0)), 2);

    if ($withdrawAmount < 100) {
        $message = "न्यूनतम विथड्रॉल राशि ₹100 होनी चाहिए!";
        if ($wantsJson) {
            respondApi(false, $message, [], 400);
        }
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$userId]);
            $user = $stmt->fetch();

            if (!$user) {
                throw new Exception("यूज़र नहीं मिला!");
            }

            $currentBalance = round((float)$user['balance'], 2);

            if ($currentBalance < $withdrawAmount) {
                throw new Exception("विथड्रॉल के लिए आपके खाते में पर्याप्त बैलेंस नहीं है!");
            }

            $newBalance = round($currentBalance - $withdrawAmount, 2);
            $stmt = $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?");
            $stmt->execute([$newBalance, $userId]);

            $pdo->commit();
            $message = "सफलतापूर्वक ₹" . number_format($withdrawAmount, 2) . " का विथड्रॉल अनुरोध स्वीकार हो गया है!";
            $apiOk = true;
            $apiPayload = [
                'withdraw_amount' => $withdrawAmount,
                'balance'         => $newBalance,
            ];
            if ($wantsJson) {
                respondApi(true, $message, $apiPayload);
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = "विथड्रॉल विफल: " . $e->getMessage();
            if ($wantsJson) {
                respondApi(false, $message, [], 400);
            }
        }
    }
}

$selectedGame = $_GET['game'] ?? 'cricket_bet';
if (!isset($availableGames[$selectedGame])) {
    $selectedGame = 'cricket_bet';
}
$activeUserId = resolveAuthenticatedUserId($pdo, $inputData);
?>
<!DOCTYPE html>
<html lang="hi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cricash Dashboard</title>
    <style>
        body { font-family: Arial, sans-serif; background: #f4f6f9; padding: 20px; margin: 0; }
        .box { background: #fff; padding: 20px; max-width: 450px; margin: auto; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }
        input, select, button { width: 100%; padding: 10px; margin: 8px 0; box-sizing: border-box; }
        button { background: #007bff; color: white; border: none; cursor: pointer; border-radius: 4px; font-weight: bold; }
        button:hover { background: #0056b3; }
        .game-tabs { display: flex; gap: 8px; margin: 8px 0 12px; }
        .game-tabs a { flex: 1; text-decoration: none; }
        .game-btn-row { display: flex; gap: 8px; }
        .game-btn-row button { flex: 1; }
        .msg { color: #d9534f; font-weight: bold; margin-bottom: 10px; background: #fdf7f7; padding: 8px; border-left: 4px solid #d9534f; }
        .success { background: #e8f5e9; color: #2e7d32; border-left: 4px solid #2e7d32; padding: 8px; margin-bottom: 10px; }
        hr { border: 0; border-top: 1px solid #ddd; margin: 15px 0; }
    </style>
</head>
<body>

<div class="box">
    <h2>🏏 Cricash Dashboard</h2>

    <?php if (!empty($message)): ?>
        <div class="<?php echo ($apiOk || strpos($message, 'सफलता') !== false || strpos($message, 'बधाई') !== false) ? 'success' : 'msg'; ?>">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if ($activeUserId <= 0): ?>
        <h3>यूज़र लॉगिन</h3>
        <form method="POST">
            <input type="hidden" name="action" value="login">
            <input type="text" name="username" placeholder="यूज़रनेम दर्ज करें" required>
            <input type="password" name="password" placeholder="पासवर्ड दर्ज करें" required>
            <button type="submit">Login</button>
        </form>
        <p style="font-size: 12px; color: gray; text-align: center; margin-top: 10px;">
            (नोट: डेटाबेस में यूज़र पहले से बना होना चाहिए और पासवर्ड hashed होना चाहिए।)
        </p>
    <?php
    else:
        $stmt = $pdo->prepare("SELECT username, balance FROM users WHERE id = ?");
        $stmt->execute([$activeUserId]);
        $currentUser = $stmt->fetch();

        if (!$currentUser) {
            $_SESSION = [];
            session_destroy();
            header("Location: " . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        }
    ?>
        <h3>स्वागत है, <?php echo htmlspecialchars($currentUser['username']); ?>!</h3>
        <p style="font-size: 18px; color: #333;">
            <strong>करंट बैलेंस:</strong>
            <span style="color: #28a745;">₹<?php echo number_format((float)$currentUser['balance'], 2); ?></span>
        </p>

        <hr>

        <h3>🎮 गेम चुनें और खेलें</h3>
        <div class="game-tabs">
            <?php foreach ($availableGames as $key => $info): ?>
                <a href="?game=<?php echo urlencode($key); ?>">
                    <button type="button" style="background: <?php echo ($selectedGame === $key) ? '#111827' : '#e5e7eb'; ?>; color: <?php echo ($selectedGame === $key) ? '#fff' : '#111827'; ?>;">
                        <?php echo htmlspecialchars($info['label']); ?>
                    </button>
                </a>
            <?php endforeach; ?>
        </div>

        <form method="POST">
            <input type="hidden" name="action" value="play_game">
            <label for="game_type">गेम मोड:</label>
            <select id="game_type" name="game_type">
                <?php foreach ($availableGames as $key => $info): ?>
                    <option value="<?php echo htmlspecialchars($key); ?>" <?php echo ($selectedGame === $key) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($info['label']); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <input type="number" step="0.01" min="1" name="bet_amount" placeholder="दांव लगाने की राशि (Bet Amount)" required>

            <div class="game-btn-row">
                <button type="submit" name="game_result" value="win" style="background: #ffc107; color: #000;">Win Bet (2x)</button>
                <button type="submit" name="game_result" value="loss" style="background: #fd7e14; color: #fff;">Loss Bet</button>
            </div>
        </form>

        <hr>

        <h3>💸 पैसा निकालें (Withdrawal)</h3>
        <form method="POST">
            <input type="hidden" name="action" value="withdraw">
            <input type="number" step="0.01" min="100" name="withdraw_amount" placeholder="विथड्रॉल राशि (न्यूनतम ₹100)" required>
            <button type="submit" style="background: #28a745;">Request Withdrawal</button>
        </form>

        <br>
        <a href="?logout=true"><button type="button" style="background: #dc3545;">Logout</button></a>
    <?php endif; ?>
</div>

</body>
</html>
