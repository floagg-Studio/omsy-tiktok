<?php
header('Content-Type: application/json; charset=utf-8');

$id = (string) ($_GET['id'] ?? '');
if (!__Tiktok->valid_open_id($id)) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre id invalide']);
	exit;
}

$count = isset($_GET['count']) ? (int) $_GET['count'] : 4;
if ($count < 1 || $count > 10) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre count invalide (1 à 10)']);
	exit;
}

if (!__Tiktok->connected($id)) {
	http_response_code(404);
	echo json_encode(['error' => 'Compte non connecté']);
	exit;
}

$videos = __Tiktok->get_videos($id, $count);
if ($videos === null) {
	http_response_code(502);
	echo json_encode(['error' => 'Erreur API TikTok']);
	exit;
}

echo json_encode(['videos' => $videos]);