<?php
header('Content-Type: application/json; charset=utf-8');

// TikTok redirige le navigateur ici (GET) après l'écran de consentement.
// Adaptez la sortie (redirection vers votre front, page de succès...) selon vos besoins.
if (isset($_GET['error'])) { // le créateur a refusé
	http_response_code(400);
	echo json_encode(['error' => 'Autorisation refusée']);
	exit;
}

$res = __Tiktok->handle_callback((string) ($_GET['code'] ?? ''), (string) ($_GET['state'] ?? ''));
if (isset($res['error'])) {
	http_response_code($res['status']);
	echo json_encode(['error' => $res['error']]);
	exit;
}

echo json_encode($res);