<?php
// testmail.php - controleert of het versturen van e-mail via Resend werkt (alleen voor admins)
session_start();
if (empty($_SESSION['is_admin'])) {
    http_response_code(403);
    die('Alleen voor admins. Log eerst in op de adminpagina en open deze pagina daarna opnieuw.');
}
header('Content-Type: text/plain; charset=utf-8');

$apiKey    = getenv('RESEND_API_KEY');
$ontvanger = getenv('ALARM_EMAIL');

echo "RESEND_API_KEY ingesteld: " . ($apiKey ? 'ja' : 'NEE') . "\n";
echo "ALARM_EMAIL ingesteld:    " . ($ontvanger ? 'ja (' . substr($ontvanger, 0, 2) . '***' . strstr($ontvanger, '@') . ')' : 'NEE') . "\n";
echo "curl beschikbaar:         " . (function_exists('curl_init') ? 'ja' : 'NEE') . "\n\n";

if (!$apiKey || !$ontvanger || !function_exists('curl_init')) {
    echo "Stop: los eerst hierboven het 'NEE' op (Render > Environment).\n";
    exit;
}

$ch = curl_init('https://api.resend.com/emails');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
    'from'    => 'Brand-Melder <onboarding@resend.dev>',
    'to'      => [$ontvanger],
    'subject' => 'Testmail Brand-Melder',
    'html'    => '<p>Dit is een testmail van testmail.php op ' . date('d-m-Y H:i:s') . '.</p>',
]));
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json']);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$response = curl_exec($ch);
$code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$fout     = curl_error($ch);
curl_close($ch);

echo "HTTP-code van Resend: $code\n";
echo "Antwoord: " . ($response === false ? "geen antwoord ($fout)" : $response) . "\n\n";
echo ($code >= 200 && $code < 300)
    ? "Gelukt. Controleer je inbox (en je spam)."
    : "Mislukt. De melding hierboven zegt waarom (bv. 401 = verkeerde API-sleutel, 403 = ontvanger niet toegestaan).";
