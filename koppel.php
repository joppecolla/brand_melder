<?php
// Koppelen en ontkoppelen van brandmelders. De QR-code op een melder wijst naar koppel.php?code=...
require 'sessie.php';
require 'db.php';

$ingelogd  = !empty($_SESSION['gebruiker_id']);
$gebruiker = (int)($_SESSION['gebruiker_id'] ?? 0);

// ---------- Ontkoppelen (knop bij "Mijn melders" op het dashboard) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['actie'] ?? '') === 'ontkoppel') {
    if ($ingelogd && csrfKlopt()) {
        $melder = (string)($_POST['melder_id'] ?? '');
        $pdo->prepare("UPDATE gebruikers SET melder_ids = array_remove(melder_ids, CAST(? AS text)) WHERE id = ?")
            ->execute([$melder, $gebruiker]);
    }
    header('Location: dashBoard.php#melders');
    exit;
}

// ---------- Koppelen: alleen met een geldige code uit een QR ----------
$code = (string)($_POST['code'] ?? $_GET['code'] ?? '');
$melder = null;
if (preg_match('/^[a-f0-9]{32}$/', $code)) {
    $st = $pdo->prepare("SELECT melder_id FROM melder_koppel WHERE code = ?");
    $st->execute([$code]);
    $melder = $st->fetchColumn();
    if ($melder === false) { $melder = null; }
}

$alGekoppeld = false;
$fout = '';
if ($melder === null) {
    unset($_SESSION['koppel_code']);
    if ($code !== '') { http_response_code(404); }
} elseif (!$ingelogd) {
    $_SESSION['koppel_code'] = $code;   // na login of registratie komen we hier terug
} else {
    unset($_SESSION['koppel_code']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (csrfKlopt()) {
            $pdo->prepare("UPDATE gebruikers SET melder_ids = array_append(melder_ids, CAST(? AS text))
                           WHERE id = ? AND NOT (CAST(? AS text) = ANY(melder_ids))")
                ->execute([$melder, $gebruiker, $melder]);
            $_SESSION['bedien_melder'] = $melder;
            header('Location: dashBoard.php#melders');
            exit;
        }
        $fout = 'Je sessie was verlopen. Probeer opnieuw.';
    }
    $st = $pdo->prepare("SELECT 1 FROM gebruikers WHERE id = ? AND CAST(? AS text) = ANY(melder_ids)");
    $st->execute([$gebruiker, $melder]);
    $alGekoppeld = (bool)$st->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Melder koppelen | J&amp;J Brandmelders</title>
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
            <?php if ($ingelogd) { ?><a href="logout.php">Uitloggen</a><?php } else { ?><a href="login.php">Inloggen</a><?php } ?>
        </nav>
    </header>
    <?php require 'alarmbalk.php'; ?>

    <main class="dash-page smal">
        <section class="dash-banner">
            <div class="dash-banner-inner">
                <h1>Melder koppelen</h1>
                <p>Koppel je Brand-Melder met de QR-code</p>
            </div>
        </section>

        <div class="dash-wrap">
            <section class="card auth-card">
                <?php if ($fout) { ?><p class="auth-msg fout"><?php echo htmlspecialchars($fout); ?></p><?php } ?>

                <?php if ($melder === null) { ?>
                    <h3 class="card-title"><?php echo $code === '' ? 'Scan de QR-code' : 'Ongeldige QR-code'; ?></h3>
                    <p>Scan met de camera van je gsm de QR-code die op je brandmelder zit.</p>

                <?php } elseif (!$ingelogd) { ?>
                    <h3 class="card-title">Melder <?php echo htmlspecialchars($melder); ?> gevonden</h3>
                    <p>Log in of maak een account aan om deze melder te koppelen.</p>
                    <p><a href="login.php" class="ctrl-btn primary wide">Inloggen</a></p>
                    <p><a href="register.php" class="ctrl-btn wide">Account aanmaken</a></p>

                <?php } elseif ($alGekoppeld) { ?>
                    <h3 class="card-title">Al gekoppeld</h3>
                    <p>Melder <?php echo htmlspecialchars($melder); ?> hangt al aan je account.</p>
                    <p><a href="dashBoard.php" class="ctrl-btn primary wide">Naar het dashboard</a></p>

                <?php } else { ?>
                    <h3 class="card-title">Melder <?php echo htmlspecialchars($melder); ?> koppelen?</h3>
                    <p>Je krijgt dan de metingen en alarmmails van deze melder en kunt hem bedienen.</p>
                    <form method="post" action="koppel.php" class="auth-form">
                        <input type="hidden" name="code" value="<?php echo htmlspecialchars($code); ?>">
                        <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                        <button type="submit" class="ctrl-btn primary wide">Koppelen aan <?php echo htmlspecialchars($_SESSION['email'] ?? 'mijn account'); ?></button>
                    </form>
                <?php } ?>
            </section>
        </div>
    </main>

    <footer class="footer">
        <p>J&amp;J Brandmelders, schoolproject IoT Technologie, <?php echo date("Y"); ?></p>
    </footer>

</body>
</html>
