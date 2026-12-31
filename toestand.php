<?php
// Gedeeld door het dashboard en de alarmbalk op de andere pagina's
function pgBool($v): bool { return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1'; }

// Eigen namen voor de melders (per gebruiker, bv. "Woonkamer")
function mijnMelders(PDO $pdo, int $gebruikerId): array {
    $pdo->exec("CREATE TABLE IF NOT EXISTS melder_namen (
        gebruiker_id int  NOT NULL REFERENCES gebruikers(id) ON DELETE CASCADE,
        melder_id    text NOT NULL,
        naam         text NOT NULL,
        PRIMARY KEY (gebruiker_id, melder_id)
    )");
    $st = $pdo->prepare("SELECT m.melder_id, n.naam
                         FROM gebruikers g
                         CROSS JOIN LATERAL unnest(g.melder_ids) WITH ORDINALITY AS m(melder_id, volgorde)
                         LEFT JOIN melder_namen n ON n.gebruiker_id = g.id AND n.melder_id = m.melder_id
                         WHERE g.id = ? ORDER BY m.volgorde");
    $st->execute([$gebruikerId]);
    $mijnMelderLijst = [];   // melder-ID => naam
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $mijnMelderLijst[$m['melder_id']] = $m['naam'] ?? 'Melder ' . $m['melder_id'];
    }
    return $mijnMelderLijst;
}

// Per device van deze gebruiker: is hij online en geeft hij alarm?
function melderToestanden(PDO $pdo, int $gebruikerId, array $mijnMelderLijst): array {
    $pdo->exec("CREATE TABLE IF NOT EXISTS melder_toestand (
        melder_id        text PRIMARY KEY,
        laatste_contact timestamptz NOT NULL DEFAULT now(),
        modus            text NOT NULL DEFAULT 'online',
        alarm            boolean NOT NULL DEFAULT false,
        gedempt          boolean NOT NULL DEFAULT false,
        reden            text NOT NULL DEFAULT ''
    )");
    $st = $pdo->prepare("SELECT melder_id, modus, alarm, gedempt, reden, EXTRACT(EPOCH FROM (now() - laatste_contact)) AS seconden,
                                EXTRACT(EPOCH FROM laatste_contact) AS contact_op
                         FROM melder_toestand WHERE melder_id IN (SELECT unnest(melder_ids) FROM gebruikers WHERE id = ?)");
    $st->execute([$gebruikerId]);
    $onlineMelders = [];   
    $alarmMelders  = [];   
    $toestand      = [];   // per melder: tekst voor de tabel
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $weg   = (float)$m['seconden'] > 90;
        // Valt een melder weg tijdens een alarm, dan blijft dat alarm staan tot hij weer contact maakt (hoogstens een dag)
        $alarm = pgBool($m['alarm']) && $m['modus'] !== 'lokaal' && (float)$m['seconden'] < 86400;
        $toestand[$m['melder_id']] = $m['modus'] === 'lokaal' ? 'Lokaal' : ($alarm ? 'Alarm' : ($weg ? 'Offline' : 'Online'));
        $naam = $mijnMelderLijst[$m['melder_id']] ?? 'Melder ' . $m['melder_id'];
        if (!$weg && $m['modus'] !== 'lokaal') { $onlineMelders[] = $naam; }
        if ($alarm) {
            $waarom = ['co2' => 'CO₂ te hoog', 'temperatuur' => 'temperatuur te hoog', 'mq2' => 'rook of gas', 'handmatig' => 'handmatig alarm'][$m['reden']] ?? 'alarm';
            $alarmMelders[] = $naam . ' (' . $waarom . (pgBool($m['gedempt']) ? ', gedempt' : '')
                            . ($weg ? ', geen contact meer sinds ' . date('H:i', (int)$m['contact_op']) : '') . ')';
        }
    }
    return [$toestand, $onlineMelders, $alarmMelders];
}
