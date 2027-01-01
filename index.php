<?php require 'sessie.php';
// Tekst in de draaiende balk: eerst over onze melder, dan over rookmelders in het algemeen
$balk = [
    'De Brand-Melder speelt muziek in plaats van te piepen',
    'Rookmelders zijn verplicht in alle Belgische woningen',
    'Niet thuis? Je krijgt een mail als het alarm blijft afgaan',
    'Als je slaapt, ruik je geen rook',
    'Test je rookmelder elke maand',
    'De Brand-Melder werkt ook zonder wifi',
    'Stroom weg? De Brand-Melder gaat verder op zijn batterijen',
    'Hang op elke verdieping minstens één rookmelder',
    'Vervang je rookmelder na 10 jaar',
    'Brand? Ga naar buiten en bel 112',
];
// Onderdelen op de foto: naam, wat het doet, plaats van het nummer (% van links, % van boven), eventueel een tweede plaats
$onderdelen = [
    ['MQ-2', 'meet rook en gas', 43, 79],
    ['DHT20', 'meet temperatuur en vocht', 18.7, 61],
    ['ENS160 + AHT20', 'meet CO₂, temperatuur en vocht', 12.5, 48],
    ['MP3-speler', 'speelt 14 liedjes en ons eigen alarmlied', 25, 57],
    ['Luidspreker', 'laat het alarm horen', 8.5, 24],
    ['ESP32-S3', 'verwerkt alles en stuurt het door via wifi', 24.5, 36],
    ['Knoppen', 'alarm stoppen, muziek en wifi', 61, 56, 38, 44],
    ['LED’s', 'blauw = werkt, groen = wifi, rood = alarm', 71, 80],
    ['Voeding met batterijen', 'neemt over als de stroom uitvalt', 81.5, 41],
];
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>J&amp;J Brandmelders</title>
    <link rel="icon" href="favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="style.css">
</head>
<body>

    <header class="sticky-header" id="topbar">
        <a href="index.php" class="logo"><img src="logo.svg" width="42" height="42" alt=""><span>J&amp;J <b>Brandmelders</b></span></a>
        <nav>
            <a href="index.php" class="active">Home</a>
            <a href="dashBoard.php">Dashboard</a>
            <?php if (!empty($_SESSION['is_admin'])) { ?><a href="admin.php">Admin</a><a href="qr.php">QR-codes</a><?php } ?>
            <?php if (isset($_SESSION['gebruiker_id'])) { ?><a href="logout.php">Uitloggen</a><?php } else { ?><a href="login.php">Inloggen</a><?php } ?>
        </nav>
    </header>
    <?php require 'alarmbalk.php'; ?>

    <main class="home">

        <section class="balk" aria-label="Weetjes over de Brand-Melder en rookmelders">
            <div class="balk-spoor">
                <?php foreach ([false, true] as $herhaling) { ?>
                    <ul<?php echo $herhaling ? ' aria-hidden="true"' : ''; ?>>
                        <?php foreach ($balk as $zin) { ?><li><?php echo $zin; ?></li><?php } ?>
                    </ul>
                <?php } ?>
            </div>
        </section>

        <div class="home-wrap">

            <h1>Zelfgebouwde rookmelder met eigen dashboard</h1>
            <p class="home-intro">
                De Brand-Melder van J&amp;J Brandmelders meet rook, gas, temperatuur en CO₂. Bij gevaar speelt
                hij muziek. Zet niemand hem binnen een minuut stil, dan zie je het alarm
                op je <a href="dashBoard.php">dashboard</a> en krijg je een mail.
            </p>

            <section class="toestel">
                <div class="toestel-foto">
                    <img src="melder.jpg" width="1125" height="600" alt="De Brand-Melder: printplaat met ESP32-S3, sensoren, luidspreker, LED’s en voeding met batterijen">
                    <?php foreach ($onderdelen as $i => $deel) { foreach (array_chunk(array_slice($deel, 2), 2) as [$x, $y]) { ?><span style="left: <?php echo $x; ?>%; top: <?php echo $y; ?>%" aria-hidden="true"><?php echo $i + 1; ?></span><?php } } ?>
                </div>
                <ol>
                    <?php foreach ($onderdelen as [$naam, $doet]) { ?><li><strong><?php echo $naam; ?></strong> <?php echo $doet; ?></li><?php } ?>
                </ol>
            </section>

            <section class="home-tekst">
                <h2>Wanneer gaat het alarm af?</h2>
                <table>
                    <tr><td>Rook of gas</td><td>boven 0,3 V op de MQ-2</td></tr>
                    <tr><td>Temperatuur</td><td>boven 35 °C</td></tr>
                    <tr><td>CO₂ (geschat)</td><td>boven 1000 ppm</td></tr>
                </table>
                <p>Dit zijn de standaardwaarden. Alleen de admin kan de grens voor rook en CO₂ aanpassen.</p>
            </section>

            <section class="home-tekst">
                <h2>De knoppen op de melder</h2>
                <table>
                    <tr><td>Knop 1</td><td>stopt het alarm, vijf minuten lang</td></tr>
                    <tr><td>Knop 2</td><td>speelt een willekeurig liedje</td></tr>
                    <tr><td>Samen</td><td>zet de wifi aan of uit</td></tr>
                </table>
                <p>Zonder wifi blijft de melder meten en alarm geven, maar krijg je geen mail.</p>
            </section>

            <figure class="home-dashboard">
                <picture>
                    <source media="(max-width: 700px)" srcset="dashboard-gsm.png" width="740" height="491">
                    <img src="dashboard.png" width="1600" height="590" loading="lazy" alt="Dashboard met grafieken van temperatuur en CO₂ voor twee melders">
                </picture>
                <figcaption>Het dashboard, hier met voorbeeldgegevens.</figcaption>
            </figure>

            <section class="home-tekst">
                <h2>Een melder koppelen</h2>
                <p>
                    <a href="register.php">Maak een account</a> en scan de QR-code op de
                    melder. Daarna zie je de metingen en kies je zelf het volume en het liedje.
                </p>
                <h2>Over dit project</h2>
                <p>
                    De Brand-Melder is een schoolproject voor het vak IoT Technologie.
                    Het is een prototype en geen gekeurde rookmelder.
                </p>
            </section>
        </div>
    </main>

    <footer class="footer">
        <p>J&amp;J Brandmelders, schoolproject IoT Technologie, <?php echo date("Y"); ?></p>
    </footer>

</body>
</html>
