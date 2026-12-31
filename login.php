<?php
require 'sessie.php';
require 'db.php';

$fout = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email      = strtolower(trim($_POST['email'] ?? ''));
    $wachtwoord = (string)($_POST['wachtwoord'] ?? '');

    // Na 10 foute pogingen in 15 minuten is dit e-mailadres even geblokkeerd
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_pogingen (
        email      text NOT NULL,
        geprobeerd timestamptz NOT NULL DEFAULT now()
    )");
    $pdo->exec("DELETE FROM login_pogingen WHERE geprobeerd < now() - interval '15 minutes'");
    $st = $pdo->prepare("SELECT count(*) FROM login_pogingen WHERE email = ?");
    $st->execute([$email]);
    $geblokkeerd = (int)$st->fetchColumn() >= 10;

    $st = $pdo->prepare("SELECT id, email, wachtwoord_hash, is_admin, array_to_json(melder_ids) AS melder_ids FROM gebruikers WHERE email = ?");
    $st->execute([$email]);
    $g = $st->fetch(PDO::FETCH_ASSOC);

    if (!$geblokkeerd && $g && password_verify($wachtwoord, $g['wachtwoord_hash'])) {
        $pdo->prepare("DELETE FROM login_pogingen WHERE email = ?")->execute([$email]);
        session_regenerate_id(true);
        $_SESSION['gebruiker_id'] = (int)$g['id'];
        $_SESSION['email']        = $g['email'];
        $_SESSION['melder_ids']   = json_decode($g['melder_ids'], true) ?: [];
        $_SESSION['is_admin']     = ($g['is_admin'] === true || $g['is_admin'] === 't');
        header('Location: ' . naLoginUrl());
        exit;
    }
    if ($geblokkeerd) {
        http_response_code(429);
        $fout = 'Te veel foute pogingen. Probeer het over 15 minuten opnieuw.';
    } else {
        $pdo->prepare("INSERT INTO login_pogingen (email) VALUES (?)")->execute([$email]);
        $fout = 'E-mailadres of wachtwoord is fout.';
    }
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inloggen | J&amp;J Brandmelders</title>
    <link rel="icon" href="favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="style.css">
</head>
<body>

    <header class="sticky-header" id="topbar">
        <a href="index.php" class="logo"><img src="logo.svg" width="42" height="42" alt=""><span>J&amp;J <b>Brandmelders</b></span></a>
        <nav>
            <a href="index.php">Home</a>
            <a href="dashBoard.php">Dashboard</a>
            <?php if (!empty($_SESSION['is_admin'])) { ?><a href="admin.php">Admin</a><a href="qr.php">QR-codes</a><?php } ?>
            <a href="login.php" class="active">Inloggen</a>
        </nav>
    </header>

    <main class="dash-page smal">
        <section class="dash-banner">
            <div class="dash-banner-inner">
                <h1>Inloggen</h1>
                <p>Log in om je Brand-Melders te bekijken</p>
            </div>
        </section>

        <div class="dash-wrap">
            <section class="card auth-card">
                <?php if (isset($_GET['uit'])) { ?><p class="auth-msg">Je bent uitgelogd.</p><?php } ?>
                <?php if ($fout) { ?><p class="auth-msg fout"><?php echo htmlspecialchars($fout); ?></p><?php } ?>

                <form method="post" class="auth-form">
                    <label>
                        <span>E-mailadres</span>
                        <input type="email" name="email" value="<?php echo htmlspecialchars($email); ?>" required autocomplete="email">
                    </label>
                    <label>
                        <span>Wachtwoord</span>
                        <input type="password" name="wachtwoord" required autocomplete="current-password">
                    </label>
                    <button type="submit" class="ctrl-btn primary wide">Inloggen</button>
                </form>

                <p class="auth-switch">Nog geen account? <a href="register.php">Registreer hier</a></p>
            </section>
        </div>
    </main>

    <footer class="footer">
        <p>J&amp;J Brandmelders, schoolproject IoT Technologie, <?php echo date("Y"); ?></p>
    </footer>

</body>
</html>