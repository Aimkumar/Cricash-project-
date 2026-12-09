<?php
session_start();

// 1. DATABASE CONNECTION (TiDB Cloud + SSL/TLS)
$host = getenv('DB_HOST') ?: 'localhost';
$port = getenv('DB_PORT') ?: 4000;
$db   = getenv('DB_NAME') ?: 'test';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';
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
    die("Connection failed: " . htmlspecialchars($e->getMessage()));
}

$message = "";

// 2. LOGOUT LOGIC
if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header("Location: " . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// 3. LOGIN LOGIC
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username !== '' && $password !== '') {
        $stmt = $pdo->prepare("SELECT id, username, password FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $userData = $stmt->fetch();

        if ($userData && password_verify($password, $userData['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$userData['id'];
            header("Location: " . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        } else {
            $message = "गलत यूज़रनेम या पासवर्ड!";
        }
    } else {
        $message = "कृपया सभी फील्ड भरें!";
    }
}

// 4. GAME PLAY / BETTING LOGIC
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'play_game') {
    if (!isset($_SESSION['user_id'])) {
        die("पहले लॉगिन करें!");
    }

    $userId     = (int)$_SESSION['user_id'];
    $betAmount  = round(floatval($_POST['bet_amount'] ?? 0), 2);
    $gameResult = $_POST['game_result'] ?? '';

    if ($betAmount <= 0) {
        $message = "कृपया सही राशि दर्ज करें!";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$userId]);
            $user = $stmt->fetch();

            if (!$user) {
                throw new Exception("यूज़र नहीं मिला!");
            }

            $currentBalance = (float)$user['balance'];

            if ($gameResult === 'loss') {
                if ($currentBalance < $betAmount) {
                    throw new Exception("गेम खेलने के लिए पर्याप्त बैलेंस नहीं है!");
                }
                $stmt = $pdo->prepare("UPDATE users SET balance = balance - ? WHERE id = ?");
                $stmt->execute([$betAmount, $userId]);
                $message = "आप गेम हार गए! ₹" . number_format($betAmount, 2) . " कट गए।";
            } elseif ($gameResult === 'win') {
                if ($currentBalance < $betAmount) {
                    throw new Exception("दांव लगाने के लिए पर्याप्त बैलेंस नहीं है!");
                }
                $winAmount = round($betAmount * 2, 2);
                $stmt = $pdo->prepare("UPDATE users SET balance = balance + ? WHERE id = ?");
                $stmt->execute([$winAmount, $userId]);
                $message = "बधाई हो! आप गेम जीत गए और ₹" . number_format($winAmount, 2) . " मिल गए!";
            } else {
                throw new Exception("अमान्य गेम परिणाम!");
            }

            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = "गेम त्रुटि: " . $e->getMessage();
        }
    }
}

// 5. WITHDRAWAL LOGIC
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'withdraw') {
    if (!isset($_SESSION['user_id'])) {
        die("पहले लॉगिन करें!");
    }

    $userId         = (int)$_SESSION['user_id'];
    $withdrawAmount = round(floatval($_POST['withdraw_amount'] ?? 0), 2);

    if ($withdrawAmount < 50) {
        $message = "न्यूनतम विथड्रॉल राशि ₹50 होनी चाहिए!";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT balance FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$userId]);
            $user = $stmt->fetch();

            if (!$user) {
                throw new Exception("यूज़र नहीं मिला!");
            }

            if ((float)$user['balance'] < $withdrawAmount) {
                throw new Exception("विथड्रॉल के लिए आपके खाते में पर्याप्त बैलेंस नहीं है!");
            }

            $stmt = $pdo->prepare("UPDATE users SET balance = balance - ? WHERE id = ?");
            $stmt->execute([$withdrawAmount, $userId]);

            $pdo->commit();
            $message = "सफलतापूर्वक ₹" . number_format($withdrawAmount, 2) . " का विथड्रॉल अनुरोध स्वीकार हो गया है!";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = "विथड्रॉल विफल: " . $e->getMessage();
        }
    }
}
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
        .msg { color: #d9534f; font-weight: bold; margin-bottom: 10px; background: #fdf7f7; padding: 8px; border-left: 4px solid #d9534f; }
        .success { background: #e8f5e9; color: #2e7d32; border-left: 4px solid #2e7d32; padding: 8px; margin-bottom: 10px; }
        hr { border: 0; border-top: 1px solid #ddd; margin: 15px 0; }
    </style>
</head>
<body>

<div class="box">
    <h2>🏏 Cricash Dashboard</h2>

    <?php if (!empty($message)): ?>
        <div class="<?php echo (strpos($message, 'सफलता') !== false || strpos($message, 'बधाई') !== false) ? 'success' : 'msg'; ?>">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if (!isset($_SESSION['user_id'])): ?>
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
        $stmt->execute([$_SESSION['user_id']]);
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

        <h3>🎮 क्रिकेट गेम खेलें (Bet)</h3>
        <form method="POST">
            <input type="hidden" name="action" value="play_game">
            <input type="number" step="0.01" min="1" name="bet_amount" placeholder="दांव लगाने की राशि (Bet Amount)" required>
            <select name="game_result">
                <option value="win">जीत (Win - डबल पैसा पाएं)</option>
                <option value="loss">हार (Loss - पैसा कटेगा)</option>
            </select>
            <button type="submit" style="background: #ffc107; color: #000;">Play Game</button>
        </form>

        <hr>

        <h3>💸 पैसा निकालें (Withdrawal)</h3>
        <form method="POST">
            <input type="hidden" name="action" value="withdraw">
            <input type="number" step="0.01" min="50" name="withdraw_amount" placeholder="विथड्रॉल राशि (न्यूनतम ₹50)" required>
            <button type="submit" style="background: #28a745;">Request Withdrawal</button>
        </form>

        <br>
        <a href="?logout=true"><button type="button" style="background: #dc3545;">Logout</button></a>
    <?php endif; ?>
</div>

</body>
</html>
