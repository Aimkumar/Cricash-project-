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

function respondJson(bool $ok, string $message, array $extra = [], int $statusCode = 200): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge([
        'ok'      => $ok,
        'message' => $message,
    ], $extra), JSON_UNESCAPED_UNICODE);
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
    respondJson(false, "Database connection failed: " . $e->getMessage(), [], 500);
}

// 3. INPUT PARSING (JSON + Form POST/GET)
$rawInput  = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true);
if (!is_array($jsonInput)) {
    $jsonInput = [];
}

$inputData = array_merge($_GET, $_POST, $jsonInput);
$action    = strtolower(trim((string)($inputData['action'] ?? '')));

$availableGames = [
    'cricket_bet'  => ['label' => 'Cricket Bet', 'multiplier' => 2.0],
    'dragon_tiger' => ['label' => 'Dragon Tiger', 'multiplier' => 2.0],
];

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

// 4. API STATUS / PING
if ($action === '' || $action === 'status' || $action === 'ping') {
    respondJson(true, "Cricash JSON API ready.", [
        'endpoints' => ['login', 'balance', 'play_game', 'withdraw', 'logout'],
        'games'     => $availableGames,
    ]);
}

// 5. LOGOUT
if ($action === 'logout') {
    $uid = resolveAuthenticatedUserId($pdo, $inputData);
    if ($uid > 0 && hasApiTokenColumn($pdo)) {
        $stmt = $pdo->prepare("UPDATE users SET api_token = NULL WHERE id = ?");
        $stmt->execute([$uid]);
    }
    $_SESSION = [];
    session_destroy();
    respondJson(true, "Logged out successfully.");
}

// 6. LOGIN (Username + Password -> DB User + Balance + Token)
if ($action === 'login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respondJson(false, "Use POST method for login.", [], 405);
    }

    $username = trim((string)($inputData['username'] ?? ''));
    $password = (string)($inputData['password'] ?? '');

    if ($username === '' || $password === '') {
        respondJson(false, "Username and password are required.", [], 400);
    }

    $hasTokenCol = hasApiTokenColumn($pdo);
    $stmt = $pdo->prepare("SELECT id, username, password, balance FROM users WHERE username = ? LIMIT 1");
    $stmt->execute([$username]);
    $userData = $stmt->fetch();

    if (!$userData || !password_verify($password, $userData['password'])) {
        respondJson(false, "Invalid username or password.", [], 401);
    }

    session_regenerate_id(true);
    $userId = (int)$userData['id'];
    $_SESSION['user_id'] = $userId;

    $token = null;
    if ($hasTokenCol) {
        $token = bin2hex(random_bytes(32));
        $upd = $pdo->prepare("UPDATE users SET api_token = ? WHERE id = ?");
        $upd->execute([$token, $userId]);
    }

    respondJson(true, "Login successful.", [
        'user' => [
            'id'       => $userId,
            'username' => $userData['username'],
            'balance'  => round((float)$userData['balance'], 2),
        ],
        'token' => $token,
    ]);
}

// 7. BALANCE / CURRENT USER
if ($action === 'balance' || $action === 'me') {
    $userId = resolveAuthenticatedUserId($pdo, $inputData);
    if ($userId <= 0) {
        respondJson(false, "Unauthorized. Login or send valid token.", [], 401);
    }

    $stmt = $pdo->prepare("SELECT id, username, balance FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $u = $stmt->fetch();

    if (!$u) {
        respondJson(false, "User not found.", [], 404);
    }

    respondJson(true, "Balance fetched.", [
        'user' => [
            'id'       => (int)$u['id'],
            'username' => $u['username'],
            'balance'  => round((float)$u['balance'], 2),
        ],
        'games' => $availableGames,
    ]);
}

// 8. PLAY GAME / BETTING (PDO Transaction + FOR UPDATE)
if ($action === 'play_game') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respondJson(false, "Use POST method for play_game.", [], 405);
    }

    $userId = resolveAuthenticatedUserId($pdo, $inputData);
    if ($userId <= 0) {
        respondJson(false, "Unauthorized. Login or send valid token.", [], 401);
    }

    $betAmount   = round(floatval($inputData['bet_amount'] ?? ($inputData['amount'] ?? 0)), 2);
    $rawGameKey  = strtolower(trim((string)($inputData['game_type'] ?? ($inputData['game'] ?? 'cricket_bet'))));
    $safeGameKey = preg_replace('/[^a-z0-9_-]/', '', $rawGameKey);
    if ($safeGameKey === '') {
        $safeGameKey = 'cricket_bet';
    }

    $gameResult = strtolower(trim((string)($inputData['game_result'] ?? ($inputData['result'] ?? ''))));

    if (isset($availableGames[$safeGameKey])) {
        $gameName   = $availableGames[$safeGameKey]['label'];
        $multiplier = (float)$availableGames[$safeGameKey]['multiplier'];
    } else {
        $gameName   = ucwords(str_replace(['_', '-'], ' ', $safeGameKey));
        $multiplier = isset($inputData['multiplier']) && is_numeric($inputData['multiplier']) && (float)$inputData['multiplier'] > 0
            ? min(10.0, round((float)$inputData['multiplier'], 2))
            : 2.0;
    }

    if ($betAmount <= 0) {
        respondJson(false, "Invalid bet amount.", [], 400);
    }

    if ($gameResult !== 'win' && $gameResult !== 'loss') {
        respondJson(false, "Invalid game result. Use 'win' or 'loss'.", [], 400);
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user) {
            throw new Exception("User not found.");
        }

        $currentBalance = round((float)$user['balance'], 2);

        if ($currentBalance < $betAmount) {
            throw new Exception("Insufficient balance.");
        }

        $payoutAmount = 0.00;
        if ($gameResult === 'loss') {
            $newBalance = round($currentBalance - $betAmount, 2);
            $stmt = $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?");
            $stmt->execute([$newBalance, $userId]);
            $msg = "$gameName loss: ₹" . number_format($betAmount, 2) . " deducted.";
        } else {
            $payoutAmount = round($betAmount * $multiplier, 2);
            $newBalance   = round($currentBalance + $payoutAmount, 2);
            $stmt = $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?");
            $stmt->execute([$newBalance, $userId]);
            $msg = "$gameName win: ₹" . number_format($payoutAmount, 2) . " credited.";
        }

        $pdo->commit();

        respondJson(true, $msg, [
            'game'          => $safeGameKey,
            'game_name'     => $gameName,
            'result'        => $gameResult,
            'bet_amount'    => $betAmount,
            'payout_amount' => $payoutAmount,
            'balance'       => $newBalance,
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        respondJson(false, "Game error: " . $e->getMessage(), [], 400);
    }
}

// 9. WITHDRAWAL (PDO Transaction + FOR UPDATE, Min ₹100)
if ($action === 'withdraw') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respondJson(false, "Use POST method for withdraw.", [], 405);
    }

    $userId = resolveAuthenticatedUserId($pdo, $inputData);
    if ($userId <= 0) {
        respondJson(false, "Unauthorized. Login or send valid token.", [], 401);
    }

    $withdrawAmount = round(floatval($inputData['withdraw_amount'] ?? ($inputData['amount'] ?? 0)), 2);

    if ($withdrawAmount < 100) {
        respondJson(false, "Minimum withdrawal amount is ₹100.", [], 400);
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user) {
            throw new Exception("User not found.");
        }

        $currentBalance = round((float)$user['balance'], 2);

        if ($currentBalance < $withdrawAmount) {
            throw new Exception("Insufficient balance for withdrawal.");
        }

        $newBalance = round($currentBalance - $withdrawAmount, 2);
        $stmt = $pdo->prepare("UPDATE users SET balance = ? WHERE id = ?");
        $stmt->execute([$newBalance, $userId]);

        $pdo->commit();

        respondJson(true, "Withdrawal request accepted for ₹" . number_format($withdrawAmount, 2) . ".", [
            'withdraw_amount' => $withdrawAmount,
            'balance'         => $newBalance,
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        respondJson(false, "Withdrawal failed: " . $e->getMessage(), [], 400);
    }
}

respondJson(false, "Unknown action.", [], 400);
