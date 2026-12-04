<?php
header('Content-Type: application/json; charset=utf-8');
error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED);

$host = getenv('NEON_HOST');
$db   = getenv('NEON_DB');
$user = getenv('NEON_USER');
$pass = getenv('NEON_PASS');
$port = getenv('NEON_PORT') ?: '5432';

// Het maximum aantal liedjes op je SD-kaart
$maxLiedjes = 14;

try {
    $pdo = new PDO("pgsql:host=$host;port=$port;dbname=$db;sslmode=require", $user, $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
} catch (PDOException $e) {
    error_log('api.php database: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'fout' => 'database', 'detail' => getenv('API_DEBUG') ? $e->getMessage() : null]);
    exit;
}

function pgBool($v): bool { return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1'; }
function meld(PDO $pdo, string $tekst, string $niveau, ?string $melderId = null): void {
    $pdo->exec("ALTER TABLE meldingen ADD COLUMN IF NOT EXISTS melder_id text");
    $pdo->prepare("INSERT INTO meldingen (tekst, niveau, melder_id) VALUES (?, ?, ?)")->execute([$tekst, $niveau, $melderId]);
    // Per melder blijven alleen de 20 nieuwste meldingen bewaard
    $pdo->prepare("DELETE FROM meldingen WHERE ctid IN (SELECT ctid FROM meldingen WHERE melder_id IS NOT DISTINCT FROM ?
                                                        ORDER BY created_at DESC OFFSET 20)")->execute([$melderId]);
}

// Bediening per melder (muziek, liedje, volume, aan/uit): elke melder krijgt zijn eigen rij
function bedieningVan(PDO $pdo, ?string $melderId, array $old): array {
    if ($melderId === null) { return $old; }
    $pdo->exec("CREATE TABLE IF NOT EXISTS melder_bediening (
        melder_id      text PRIMARY KEY,
        melder_aan     boolean NOT NULL DEFAULT true,
        muziek         boolean NOT NULL DEFAULT false,
        volume         integer NOT NULL DEFAULT 25,
        gekozen_liedje integer NOT NULL DEFAULT 1
    )");
    $pdo->prepare("INSERT INTO melder_bediening (melder_id) VALUES (?) ON CONFLICT (melder_id) DO NOTHING")->execute([$melderId]);
    $st = $pdo->prepare("SELECT melder_aan, muziek, volume, gekozen_liedje FROM melder_bediening WHERE melder_id = ?");
    $st->execute([$melderId]);
    return array_merge($old, $st->fetch(PDO::FETCH_ASSOC));
}

function ontvangersVoorMelder(PDO $pdo, ?string $melderId): array {
    $adressen = [];

    if ($melderId !== null) {
        try {
            $st = $pdo->prepare("SELECT DISTINCT email FROM gebruikers WHERE email IS NOT NULL AND ? = ANY(melder_ids)");
            $st->execute([$melderId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $mail) {
                $clean = trim((string)$mail);
                if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL)) {
                    $adressen[] = $clean;
                }
            }
        } catch (Throwable $e) {
            error_log('api.php ontvangersVoorMelder: ' . $e->getMessage());
        }
    }

    // Fallback naar ALARM_EMAIL als er geen melderId is of geen account aan deze melder gekoppeld is
    if (empty($adressen)) {
        $fallback = trim((string)getenv('ALARM_EMAIL'));
        if ($fallback !== '' && filter_var($fallback, FILTER_VALIDATE_EMAIL)) {
            $adressen[] = $fallback;
        }
    }

    return array_values(array_unique($adressen));
}

function stuurAlarmMail(string $onderwerp, string $bericht, array $ontvangers): void {
    $apiKey = getenv('RESEND_API_KEY');
    $geldigeOntvangers = [];
    foreach ($ontvangers as $mail) {
        $clean = trim((string)$mail);
        if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            $geldigeOntvangers[] = $clean;
        }
    }
    $geldigeOntvangers = array_values(array_unique($geldigeOntvangers));
    if (!$apiKey || empty($geldigeOntvangers)) return;

    // Strakke HTML-layout met alarm, noodstappen, noodnummer en reclame (zonder knop)
    $htmlInhoud = '
    <div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #ddd; border-radius: 8px; overflow: hidden;">
        <!-- Header -->
        <div style="background-color: #cc0000; color: white; padding: 20px; text-align: center;">
            <h2 style="margin: 0; font-size: 22px;">🚨 Waarschuwing Brand-Melder</h2>
        </div>

        <!-- Inhoud Bericht -->
        <div style="padding: 20px; background-color: #fff5f5;">
            <p style="font-size: 16px; color: #333; line-height: 1.5;">' . nl2br(htmlspecialchars($bericht)) . '</p>
        </div>

        <!-- Wat te doen in geval van nood (Stappenplan) -->
        <div style="background-color: #e8f4fd; border-left: 5px solid #007bff; padding: 15px 20px; margin: 20px;">
            <p style="margin: 0 0 10px 0; font-weight: bold; color: #004085; font-size: 15px;">🛡️ Wat te doen in geval van nood?</p>
            <ol style="margin: 0; padding-left: 20px; color: #004085; font-size: 14px; line-height: 1.6;">
                <li><strong>Blijf kalm</strong> en raak niet in paniek.</li>
                <li><strong>Controleer de ruimte</strong> op rook, vuur of extreme warmte.</li>
                <li><strong>Ventileer direct:</strong> open ramen en deuren als het om een hoge CO₂-waarde gaat.</li>
                <li><strong>Verlaat bij twijfel of rook direct het pand</strong> via de veiligste uitgang.</li>
                <li>Breng jezelf en anderen in veiligheid.</li>
            </ol>
        </div>

        <!-- Noodnummer Blok -->
        <div style="background-color: #fff3cd; border-left: 5px solid #ffc107; padding: 15px 20px; margin: 0 20px 20px 20px;">
            <p style="margin: 0; font-weight: bold; color: #856404; font-size: 15px;">📞 Hulpdiensten bereiken?</p>
            <p style="margin: 5px 0 0 0; color: #856404; font-size: 14px;">
                Zie je daadwerkelijk vuur, rook of vertrouw je het niet? Bel onmiddellijk de brandweer op <strong>112</strong> (noodnummer).
            </p>
        </div>

        <!-- Reclame / Promotie Blok (Zonder knop) -->
        <div style="background-color: #f8f9fa; border-top: 1px solid #eee; padding: 20px; text-align: center;">
            <h3 style="color: #333; margin-top: 0; font-size: 18px;">💡 Slimme beveiliging met de Brand-Melder</h3>
            <p style="color: #666; font-size: 14px; line-height: 1.4; max-width: 450px; margin: 0 auto; text-align: center;">
                Altijd en overal op de hoogte van de luchtkwaliteit en veiligheid in huis? Onze slimme brandmelder combineert CO₂-monitoring, real-time database-updates en zelfs vrolijke melodieën via de ingebouwde spraak- en muziekmodule!
            </p>
        </div>

        <!-- Footer -->
        <div style="background-color: #e9ecef; padding: 10px; text-align: center; font-size: 12px; color: #777;">
            Dit is een automatisch gegenereerd bericht van jouw ESP32 Brand-Melder systeem.
        </div>
    </div>';

    $data = [
        'from' => 'Brand-Melder <onboarding@resend.dev>',
        'to' => $geldigeOntvangers,
        'subject' => $onderwerp,
        'html' => $htmlInhoud
    ];

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 400) {
        error_log("Resend mail fout ($httpCode): " . $response);
    }
}

// GET = status en drempels opvragen (admin-pagina of ESP)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    try {
        $pdo->exec("ALTER TABLE melder_status ADD COLUMN IF NOT EXISTS mq2_alarm_threshold real NOT NULL DEFAULT 2.0");
        $r = $pdo->query("SELECT * FROM melder_status WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('api.php GET: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => $e->getMessage()]);
        exit;
    }
    if (!$r) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'fout' => 'Melder niet gevonden']);
        exit;
    }
    echo json_encode([
        'ok' => true,
        'melder' => pgBool($r['melder_aan']),
        'muziek' => pgBool($r['muziek']),
        'gekozen_liedje' => (int)($r['gekozen_liedje'] ?? 0),
        'volume' => (int)($r['volume'] ?? 25),
        'co2_drempel' => (int)$r['co2_alarm_threshold'],
        'mq2_drempel' => (float)($r['mq2_alarm_threshold'] ?? 2.0),
        'verzend_interval' => (int)($r['verzend_interval'] ?? 120)
    ]);
    exit;
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'fout' => 'ongeldige json']);
    exit;
}

// Website knop: Volgend liedje kiezen
if (($in['actie'] ?? '') === 'volgende') {
    try {
        $sql = "UPDATE melder_status 
                SET gekozen_liedje = CASE 
                    WHEN gekozen_liedje + 1 > :max THEN 1 
                    ELSE gekozen_liedje + 1 
                END 
                WHERE id = 1";
        $st = $pdo->prepare($sql);
        $st->execute(['max' => $maxLiedjes]);
        
        $r = $pdo->query("SELECT gekozen_liedje FROM melder_status WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        echo json_encode(['ok' => true, 'gekozen_liedje' => (int)$r['gekozen_liedje']]);
    } catch (Throwable $e) {
        error_log('api.php volgende: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => $e->getMessage()]);
    }
    exit;
}

// Website knop: Vorig liedje kiezen
if (($in['actie'] ?? '') === 'vorige') {
    try {
        $sql = "UPDATE melder_status 
                SET gekozen_liedje = CASE 
                    WHEN gekozen_liedje - 1 < 1 THEN :max 
                    ELSE gekozen_liedje - 1 
                END 
                WHERE id = 1";
        $st = $pdo->prepare($sql);
        $st->execute(['max' => $maxLiedjes]);
        
        $r = $pdo->query("SELECT gekozen_liedje FROM melder_status WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        echo json_encode(['ok' => true, 'gekozen_liedje' => (int)$r['gekozen_liedje']]);
    } catch (Throwable $e) {
        error_log('api.php vorige: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => $e->getMessage()]);
    }
    exit;
}

// Admin-pagina: Verzendinterval instellen
if (($in['actie'] ?? '') === 'verzend_interval_inst') {
    session_start();
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'fout' => 'Alleen admins mogen dit wijzigen.']);
        exit;
    }
    $w = $in['verzend_interval'] ?? null;
    if (!is_numeric($w) || (int)$w != $w || (int)$w < 10 || (int)$w > 3600) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'fout' => 'Geef een waarde tussen 10 en 3600 seconden in.']);
        exit;
    }
    try {
        $pdo->exec("ALTER TABLE melder_status ADD COLUMN IF NOT EXISTS verzend_interval integer NOT NULL DEFAULT 120");
        $st = $pdo->prepare("UPDATE melder_status SET verzend_interval = ? WHERE id = 1");
        $st->execute([(int)$w]);
        if ($st->rowCount() === 0) { throw new RuntimeException('melder_status heeft geen rij met id = 1'); }
        meld($pdo, 'Verzendinterval ingesteld op ' . (int)$w . ' seconden', 'info');
        echo json_encode(['ok' => true, 'verzend_interval' => (int)$w]);
    } catch (Throwable $e) {
        error_log('api.php verzend_interval: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => $e->getMessage()]);
    }
    exit;
}

// Admin-pagina: CO2-alarmdrempel instellen
if (($in['actie'] ?? '') === 'co2_drempel_inst') {
    session_start();
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'fout' => 'Alleen admins mogen dit wijzigen.']);
        exit;
    }
    $w = $in['co2_drempel'] ?? null;
    if (!is_numeric($w) || (int)$w != $w || (int)$w < 1 || (int)$w > 5000) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'fout' => 'Geef een waarde tussen 1 en 5000 ppm in.']);
        exit;
    }
    try {
        $st = $pdo->prepare("UPDATE melder_status SET co2_alarm_threshold = ? WHERE id = 1");
        $st->execute([(int)$w]);
        if ($st->rowCount() === 0) { throw new RuntimeException('melder_status heeft geen rij met id = 1'); }
        meld($pdo, 'CO₂-alarmwaarde ingesteld op ' . (int)$w . ' ppm', 'info');
        echo json_encode(['ok' => true, 'co2_drempel' => (int)$w]);
    } catch (Throwable $e) {
        error_log('api.php co2_drempel: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => $e->getMessage()]);
    }
    exit;
}

// Admin-pagina: MQ-2 alarmdrempel instellen (in V)
if (($in['actie'] ?? '') === 'mq2_drempel_inst') {
    session_start();
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'fout' => 'Alleen admins mogen dit wijzigen.']);
        exit;
    }
    $w = $in['mq2_drempel'] ?? null;
    if (!is_numeric($w) || (float)$w < 0.05 || (float)$w > 5.0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'fout' => 'Geef een waarde tussen 0.05 en 5.0 V in.']);
        exit;
    }
    try {
        $pdo->exec("ALTER TABLE melder_status ADD COLUMN IF NOT EXISTS mq2_alarm_threshold real NOT NULL DEFAULT 2.0");
        $st = $pdo->prepare("UPDATE melder_status SET mq2_alarm_threshold = ? WHERE id = 1");
        $st->execute([(float)$w]);
        if ($st->rowCount() === 0) { throw new RuntimeException('melder_status heeft geen rij met id = 1'); }
        meld($pdo, 'MQ-2 alarmwaarde ingesteld op ' . round((float)$w, 2) . ' V', 'info');
        echo json_encode(['ok' => true, 'mq2_drempel' => (float)$w]);
    } catch (Throwable $e) {
        error_log('api.php mq2_drempel: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => $e->getMessage()]);
    }
    exit;
}

$stap = 'start';
try {
    $stap = 'melder_status lezen';
    $pdo->exec("ALTER TABLE melder_status ADD COLUMN IF NOT EXISTS mq2_alarm_threshold real NOT NULL DEFAULT 2.0");
    $old = $pdo->query("SELECT * FROM melder_status WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!$old) { throw new RuntimeException('melder_status heeft geen rij met id = 1'); }

    $status      = (($in['status'] ?? 'online') === 'lokaal') ? 'lokaal' : 'online';
    $apparaatAan = array_key_exists('melder_aan', $in) ? (bool)$in['melder_aan'] : pgBool($old['apparaat_aan']);
    $alarm       = (bool)($in['alarm'] ?? false);
    $gedempt     = $alarm && (bool)($in['gedempt'] ?? false);
    $reden       = $alarm ? substr(preg_replace('/[^a-z0-9]/', '', strtolower((string)($in['reden'] ?? ''))), 0, 20) : '';        
    
    $melderId    = trim((string)($in['melder_id'] ?? ($in['device_id'] ?? '')));
    if (!preg_match('/^[A-Za-z0-9_-]{1,30}$/', $melderId)) { $melderId = null; }

    $heeftMeting = isset($in['temperatuur'], $in['co2']) && is_numeric($in['temperatuur']) && is_numeric($in['co2']);
    if ($heeftMeting) {
        $stap = 'meting opslaan';
        $pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS melder_id text");
        $pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS luchtvochtigheid real");
        $pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS mq2_raw integer");
        $pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS mq2_spanning real");

        $luchtvochtigheid = (isset($in['luchtvochtigheid']) && is_numeric($in['luchtvochtigheid']))
            ? (float)$in['luchtvochtigheid']
            : null;
        $mq2Raw = (isset($in['mq2_raw']) && is_numeric($in['mq2_raw']))
            ? (int)$in['mq2_raw']
            : null;
        $mq2Spanning = (isset($in['mq2_spanning']) && is_numeric($in['mq2_spanning']))
            ? (float)$in['mq2_spanning']
            : null;

        $pdo->prepare("INSERT INTO sensor_data (melder_id, temperatuur, luchtvochtigheid, co2, mq2_raw, mq2_spanning, batterij, alarm, gedempt)
                       VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS boolean), CAST(? AS boolean))")
            ->execute([
                $melderId,
                (float)$in['temperatuur'],
                $luchtvochtigheid,
                (int)$in['co2'],
                $mq2Raw,
                $mq2Spanning,
                (int)($in['batterij'] ?? 100),
                $alarm ? 'true' : 'false',
                $gedempt ? 'true' : 'false'
            ]);
    }

    $stap = 'meldingen opslaan';
    // Vorige toestand van DEZE melder (zodat meldingen van verschillende melders niet door elkaar lopen)
    $vorig = ['alarm' => $old['alarm_actief'], 'gedempt' => $old['alarm_gedempt'], 'modus' => $old['apparaat_modus'], 'aan' => $old['apparaat_aan']];
    if ($melderId !== null) {
        try {
            $st = $pdo->prepare("SELECT alarm, gedempt, modus, aan FROM melder_toestand WHERE melder_id = ?");
            $st->execute([$melderId]);
            $vorig = $st->fetch(PDO::FETCH_ASSOC) ?: ['alarm' => false, 'gedempt' => false, 'modus' => 'online', 'aan' => $apparaatAan];
        } catch (Throwable $e) {
            error_log('api.php vorige toestand: ' . $e->getMessage());
        }
    }
    $oudAlarm = pgBool($vorig['alarm']);
    if ($alarm && !$oudAlarm) {
        if ($reden === 'co2')                 $tekst = 'CO₂ te hoog' . ($heeftMeting ? ': ' . (int)$in['co2'] . ' ppm' : '');
        elseif ($reden === 'temperatuur')   $tekst = 'Temperatuur te hoog' . ($heeftMeting ? ': ' . round((float)$in['temperatuur'], 1) . ' °C' : '');
        elseif ($reden === 'mq2')           $tekst = 'Rook / gas gedetecteerd (MQ-2)' . ((isset($in['mq2_spanning']) && is_numeric($in['mq2_spanning'])) ? ': ' . round((float)$in['mq2_spanning'], 2) . ' V' : '');
        elseif ($reden === 'handmatig')     $tekst = 'Handmatig alarm op de melder';
        else                                  $tekst = 'Alarm op de melder';
        
        meld($pdo, $tekst, 'alarm', $melderId);

        // E-mail versturen naar alle accounts die aan deze melder zijn gekoppeld
        $ontvangers = ontvangersVoorMelder($pdo, $melderId);
        $melderLabel = $melderId ? "Melder $melderId" : "Onbekende melder";
        $mailTekst = "Let op!\n\nEr is een alarm afgegaan op $melderLabel.\nReden: $tekst\nTijdstip: " . date('d-m-Y H:i:s');
        stuurAlarmMail("🚨 ALARM: $tekst ($melderLabel)", $mailTekst, $ontvangers);

    } elseif (!$alarm && $oudAlarm) {
        meld($pdo, 'Alarm voorbij', 'ok', $melderId);
    }
    if ($alarm && $gedempt && !pgBool($vorig['gedempt'])) {
        meld($pdo, 'Alarm gedempt op de melder', 'info', $melderId);
    }
    if ($status === 'lokaal' && $vorig['modus'] !== 'lokaal') {
        meld($pdo, 'Melder in lokale modus gezet (op het apparaat)', 'info', $melderId);
    } elseif ($status === 'online' && $vorig['modus'] === 'lokaal') {
        meld($pdo, 'Melder weer online', 'ok', $melderId);
    }
    if ($apparaatAan !== pgBool($vorig['aan'])) {
        meld($pdo, $apparaatAan ? 'Melder ingeschakeld' : 'Melder uitgeschakeld', 'info', $melderId);
    }

    $stap = 'melder_status bijwerken';
    $pdo->prepare("UPDATE melder_status SET laatste_contact = now(), apparaat_modus = ?, apparaat_aan = CAST(? AS boolean),
                    alarm_actief = CAST(? AS boolean), alarm_gedempt = CAST(? AS boolean), alarm_reden = ? WHERE id = 1")
        ->execute([$status, $apparaatAan ? 'true' : 'false', $alarm ? 'true' : 'false', $gedempt ? 'true' : 'false', $reden]);

    if ($melderId !== null) {
        $stap = 'melder_toestand bijwerken';
        $pdo->exec("CREATE TABLE IF NOT EXISTS melder_toestand (
            melder_id        text PRIMARY KEY,
            laatste_contact timestamptz NOT NULL DEFAULT now(),
            modus            text NOT NULL DEFAULT 'online',
            alarm            boolean NOT NULL DEFAULT false,
            gedempt          boolean NOT NULL DEFAULT false,
            reden            text NOT NULL DEFAULT ''
        )");
        $pdo->exec("ALTER TABLE melder_toestand ADD COLUMN IF NOT EXISTS aan boolean NOT NULL DEFAULT true");
        $pdo->prepare("INSERT INTO melder_toestand (melder_id, laatste_contact, modus, alarm, gedempt, reden, aan)
                       VALUES (?, now(), ?, CAST(? AS boolean), CAST(? AS boolean), ?, CAST(? AS boolean))
                       ON CONFLICT (melder_id) DO UPDATE SET laatste_contact = now(), modus = EXCLUDED.modus,
                           alarm = EXCLUDED.alarm, gedempt = EXCLUDED.gedempt, reden = EXCLUDED.reden, aan = EXCLUDED.aan")
            ->execute([$melderId, $status, $alarm ? 'true' : 'false', $gedempt ? 'true' : 'false', $reden, $apparaatAan ? 'true' : 'false']);
    }

    // Antwoord terugsturen naar de ESP32 (inclusief volume, gekozen liedje en drempels)
    $stap = 'bediening lezen';
    $old = bedieningVan($pdo, $melderId, $old);
    echo json_encode([
        'ok' => true,
        'melder' => pgBool($old['melder_aan']),
        'muziek' => pgBool($old['muziek']),
        'gekozen_liedje' => (int)($old['gekozen_liedje'] ?? 0),
        'volume' => (int)($old['volume'] ?? 25),
        'co2_drempel' => (int)($old['co2_alarm_threshold'] ?? 1000),
        'mq2_drempel' => (float)($old['mq2_alarm_threshold'] ?? 2.0),
        'verzend_interval' => (int)($old['verzend_interval'] ?? 120)
    ]);

} catch (Throwable $e) {
    error_log('api.php server (' . $stap . '): ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'fout' => 'server',
        'stap' => $stap,
        'detail' => $e->getMessage()
    ]);
}
?>
