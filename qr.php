<?php
// Admin: QR-codes maken en afdrukken voor de brandmelders
require 'sessie.php';
if (empty($_SESSION['gebruiker_id'])) { header('Location: login.php'); exit; }
if (empty($_SESSION['is_admin']))     { header('Location: dashBoard.php'); exit; }
require 'db.php';

$fout = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrfKlopt()) {
    $melder = trim((string)($_POST['melder_id'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{1,30}$/', $melder)) {
        $fout = 'Ongeldig melder-ID. Gebruik enkel letters, cijfers, - en _.';
    } elseif (($_POST['actie'] ?? '') === 'sleutel_open') {
        // De eerste sleutel die binnen 15 minuten binnenkomt, wordt de sleutel van deze melder (zie api.php)
        $pdo->prepare("INSERT INTO melder_sleutel (melder_id, toegelaten_tot) VALUES (?, now() + interval '15 minutes')
                       ON CONFLICT (melder_id) DO UPDATE SET toegelaten_tot = EXCLUDED.toegelaten_tot")->execute([$melder]);
        header('Location: qr.php');
        exit;
    } elseif (($_POST['actie'] ?? '') === 'sleutel_wis') {
        $pdo->prepare("DELETE FROM melder_sleutel WHERE melder_id = ?")->execute([$melder]);
        header('Location: qr.php');
        exit;
    } else {
        // "vernieuw" maakt de oude sticker ongeldig; "maak" laat een bestaande code staan
        $conflict = ($_POST['actie'] ?? '') === 'vernieuw'
            ? 'DO UPDATE SET code = EXCLUDED.code, aangemaakt_op = now()'
            : 'DO NOTHING';
        $pdo->prepare("INSERT INTO melder_koppel (melder_id, code) VALUES (?, ?) ON CONFLICT (melder_id) $conflict")
            ->execute([$melder, bin2hex(random_bytes(16))]);
        header('Location: qr.php');
        exit;
    }
}

$codes = $pdo->query("SELECT k.melder_id, k.code, CASE WHEN s.toegelaten_tot > now() THEN 'open' WHEN s.sleutel_hash IS NOT NULL THEN 'ja' ELSE 'nee' END AS sleutel,
                             to_char(s.toegelaten_tot AT TIME ZONE 'Europe/Brussels', 'HH24:MI') AS open_tot
                      FROM melder_koppel k LEFT JOIN melder_sleutel s USING (melder_id) ORDER BY k.melder_id")->fetchAll(PDO::FETCH_ASSOC);

// Adres van de website (op Render altijd https; APP_URL kan dit overschrijven)
$host  = $_SERVER['HTTP_HOST'] ?? 'brand-melder.onrender.com';
$lokaal = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host);
$basis = rtrim(getenv('APP_URL') ?: ($lokaal ? 'http' : 'https') . '://' . $host, '/');
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR-codes | J&amp;J Brandmelders</title>
    <link rel="icon" href="favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="style.css">
    <style>
        .qr-grid { display: flex; flex-wrap: wrap; gap: 20px; margin-top: 20px; }
        .qr-kaart { text-align: center; }
        .qr-logo { display: block; margin: 0 auto 8px; }
        .qr-kaart .qr { display: flex; justify-content: center; margin: 12px 0; }
        @media print {
            .sticky-header, #alarm-wrap, .dash-banner, .niet-printen, .footer { display: none !important; }
            .qr-kaart { box-shadow: none; break-inside: avoid; }
            /* niet aangevinkte codes komen niet op papier */
            .qr-kaart:has(.kies:not(:checked)) { display: none; }
        }
        .kies-rij { display: flex; align-items: center; justify-content: center; gap: 8px; margin-bottom: 8px; cursor: pointer; }
        .kies-rij input { width: 18px; height: 18px; }
        .sleutel { margin-top: 14px; padding-top: 12px; border-top: 1px solid #d9d9d4; max-width: 230px; }
        .sleutel p { margin: 0 0 8px; font-size: 15px; }
        .sleutel .ctrl-btn + .ctrl-btn { margin-top: 8px; }
        @media screen {
            .qr-kaart:has(.kies:not(:checked)) { opacity: .5; }
        }
    </style>
</head>
<body>

    <header class="sticky-header" id="topbar">
        <a href="index.php" class="logo"><img src="logo.svg" width="42" height="42" alt=""><span>J&amp;J <b>Brandmelders</b></span></a>
        <nav>
            <a href="index.php">Home</a>
            <a href="dashBoard.php">Dashboard</a>
            <a href="admin.php">Admin</a>
            <a href="qr.php" class="active">QR-codes</a>
            <a href="logout.php">Uitloggen</a>
        </nav>
    </header>
    <?php require 'alarmbalk.php'; ?>

    <main class="dash-page">
        <section class="dash-banner">
            <div class="dash-banner-inner">
                <h1>QR-codes</h1>
                <p>Maak en print de koppelcode van elke brandmelder</p>
            </div>
        </section>

        <div class="dash-wrap">
            <section class="card auth-card niet-printen">
                <h3 class="card-title">Nieuwe QR-code</h3>
                <?php if ($fout) { ?><p class="auth-msg fout"><?php echo htmlspecialchars($fout); ?></p><?php } ?>
                <form method="post" class="auth-form">
                    <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                    <label>
                        <span>Melder-ID (zoals in de ESP-code)</span>
                        <input type="text" name="melder_id" maxlength="30" placeholder="bv. 1" required>
                    </label>
                    <button type="submit" name="actie" value="maak" class="ctrl-btn primary wide">QR-code maken</button>
                </form>
                <?php if ($codes) { ?>
                <p><label class="kies-rij"><input type="checkbox" id="kiesAlles" checked> Alles selecteren</label></p>
                <p><button type="button" class="ctrl-btn wide" id="printKnop" onclick="print()">Selectie afdrukken</button></p>
                <?php } ?>
            </section>

            <div class="qr-grid">
                <?php foreach ($codes as $c) { ?>
                <section class="card qr-kaart">
                    <label class="kies-rij niet-printen"><input type="checkbox" class="kies" checked> Afdrukken</label>
                    <img src="logo.svg" class="qr-logo" width="56" height="56" alt="J&amp;J Brandmelders">
                    <strong>Brand-Melder <?php echo htmlspecialchars($c['melder_id']); ?></strong>
                    <div class="qr" data-url="<?php echo htmlspecialchars($basis . '/koppel.php?code=' . $c['code']); ?>"></div>
                    <small>Scan om te koppelen</small>
                    <form method="post" class="niet-printen" onsubmit="return confirm('Nieuwe code maken? De oude sticker werkt dan niet meer.')">
                        <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                        <input type="hidden" name="melder_id" value="<?php echo htmlspecialchars($c['melder_id']); ?>">
                        <button type="submit" name="actie" value="vernieuw" class="ctrl-btn danger wide">Nieuwe code</button>
                    </form>
                    <form method="post" class="niet-printen sleutel">
                        <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                        <input type="hidden" name="melder_id" value="<?php echo htmlspecialchars($c['melder_id']); ?>">
                        <?php if ($c['sleutel'] === 'open') { ?>
                        <p>Wacht tot <?php echo $c['open_tot']; ?> op de sleutel van de melder. Herlaad daarna deze pagina.</p>
                        <?php } elseif ($c['sleutel'] === 'ja') { ?>
                        <p>Beveiligd met een sleutel</p>
                        <button type="submit" name="actie" value="sleutel_wis" class="ctrl-btn wide" onclick="return confirm('Sleutel verwijderen? Daarna aanvaardt de website ook berichten zonder sleutel.')">Sleutel verwijderen</button>
                        <?php } else { ?>
                        <p>Nog geen sleutel</p>
                        <?php } ?>
                        <?php if ($c['sleutel'] !== 'open') { ?>
                        <button type="submit" name="actie" value="sleutel_open" class="ctrl-btn wide" onclick="return confirm('Heeft deze melder de nieuwe ESP-code al? Daarna aanvaardt de website alleen nog berichten met zijn sleutel.')">Nieuwe sleutel toelaten</button>
                        <?php } ?>
                    </form>
                </section>
                <?php } ?>
            </div>
        </div>
    </main>

    <footer class="footer">
        <p>J&amp;J Brandmelders, schoolproject IoT Technologie, <?php echo date("Y"); ?></p>
    </footer>

    <!-- QR-code wordt in de browser getekend; de code gaat niet naar een externe dienst -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script>
    document.querySelectorAll('.qr').forEach(el => new QRCode(el, { text: el.dataset.url, width: 200, height: 200 }));

    // Kiezen welke codes je afdrukt
    const vakjes = [...document.querySelectorAll('.kies')];
    const alles  = document.getElementById('kiesAlles');
    const knop   = document.getElementById('printKnop');
    function werkBij() {
        const n = vakjes.filter(v => v.checked).length;
        alles.checked = n === vakjes.length;
        alles.indeterminate = n > 0 && n < vakjes.length;
        knop.textContent = n === 1 ? '1 code afdrukken' : n + ' codes afdrukken';
        knop.disabled = n === 0;
    }
    if (knop) {
        vakjes.forEach(v => v.addEventListener('change', werkBij));
        alles.addEventListener('change', () => { vakjes.forEach(v => v.checked = alles.checked); werkBij(); });
        werkBij();
    }
    </script>
</body>
</html>
