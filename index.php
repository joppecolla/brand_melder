<?php session_start();
// Tekst in de draaiende balk: eerst over onze melder, dan over rookmelders in het algemeen
$balk = [
    'Volg je Brand-Melder live op je gsm',
    'Rookmelders zijn verplicht in alle Belgische woningen',
    'E-mail zodra het alarm afgaat',
    'Als je slaapt, ruik je geen rook',
    'Geen saaie piep, maar muziek',
    'Test je rookmelder elke maand',
    'Blijft waken, ook zonder wifi',
    'Hang op elke verdieping minstens één rookmelder',
    'Meet rook, temperatuur, CO₂ en vocht',
    'Vervang je rookmelder na 10 jaar',
    'Brand? Ga naar buiten en bel 112',
];
// Zet een eigen foto van de melder in de map als melder.jpg, dan verschijnt ze vanzelf
$foto = is_file(__DIR__ . '/melder.jpg');
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Brand-Melder | Rookmelder die je op je gsm volgt</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>

    <header class="sticky-header" id="topbar">
        <a href="index.php" class="logo">Brand-Melder</a>
        <nav>
            <a href="index.php" class="active">Home</a>
            <a href="dashBoard.php">Dashboard</a>
            <?php if (!empty($_SESSION['is_admin'])) { ?><a href="admin.php">Admin</a><a href="qr.php">QR-codes</a><?php } ?>
            <?php if (isset($_SESSION['gebruiker_id'])) { ?><a href="logout.php">Uitloggen</a><?php } else { ?><a href="login.php">Login</a><?php } ?>
        </nav>
    </header>

    <main>

        <section class="home-kop">
            <div class="home-kop-inhoud<?php echo $foto ? ' met-foto' : ''; ?>">
                <div>
                    <h1>Een rookmelder die je op je gsm kunt volgen</h1>
                    <p>
                        De Brand-Melder meet rook, temperatuur en lucht in de kamer.
                        Gaat er iets mis, dan speelt hij muziek, gaan de rode
                        lampjes aan en krijg je een e-mail.
                    </p>
                    <a href="dashBoard.php" class="home-knop">Naar het dashboard</a>
                </div>
                <?php if ($foto) { ?><img src="melder.jpg" alt="Onze Brand-Melder"><?php } ?>
            </div>
        </section>

        <section class="balk" aria-label="Over de Brand-Melder en rookmelders">
            <div class="balk-spoor">
                <?php foreach ([false, true] as $herhaling) { ?>
                    <ul<?php echo $herhaling ? ' aria-hidden="true"' : ''; ?>>
                        <?php foreach ($balk as $zin) { ?><li><?php echo $zin; ?></li><?php } ?>
                    </ul>
                <?php } ?>
            </div>
        </section>

        <section class="home-blok">
            <h2>Wat hij doet</h2>
            <dl class="home-lijst">
                <div>
                    <dt>Rook en gas opmerken</dt>
                    <dd>Een MQ-2-sensor slaat alarm bij rook of gas. De eerste drie minuten warmt hij op.</dd>
                </div>
                <div>
                    <dt>Temperatuur en lucht meten</dt>
                    <dd>Boven 35 °C of bij te veel CO₂ gaat het alarm ook af. De luchtvochtigheid zie je erbij.</dd>
                </div>
                <div>
                    <dt>Waarschuwen</dt>
                    <dd>Muziek uit de speaker, rode lampjes en een e-mail naar wie de melder gekoppeld heeft.</dd>
                </div>
                <div>
                    <dt>Even stil bij vals alarm</dt>
                    <dd>Aangebrande toast? Met één druk op de knop is hij vijf minuten stil en kun je verluchten.</dd>
                </div>
            </dl>
        </section>

        <section class="home-blok">
            <h2>Zo begin je</h2>
            <ol class="home-stappen">
                <li>Maak een account aan.</li>
                <li>Scan de QR-code op je melder om hem te koppelen.</li>
                <li>Volg de metingen op het dashboard en kies daar het volume en het liedje.</li>
            </ol>
        </section>

        <section class="home-blok">
            <h2>Over dit project</h2>
            <p>
                We bouwden de Brand-Melder zelf met een ESP32-S3, voor het vak
                IoT Technologie. Het is een schoolproject en geen gekeurde
                rookmelder: hang dus altijd ook een echte rookmelder.
            </p>
        </section>

    </main>

    <footer class="footer">
        <div>
            <strong>Brand-Melder</strong>
            <p>Schoolproject IoT Technologie</p>
        </div>
        <div class="footer-links">
            <a href="dashBoard.php">Dashboard</a>
            <a href="login.php">Login</a>
        </div>
        <p class="copyright">© <?php echo date("Y"); ?> Brand-Melder</p>
    </footer>

    <script>
    // Bovenbalk wordt compacter bij scrollen
    const topbar = document.getElementById('topbar');
    addEventListener('scroll', () => topbar.classList.toggle('scrolled', scrollY > 30), {passive:true});
    </script>
</body>
</html>
