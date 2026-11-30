<?php
header('Content-Type: application/json; charset=utf-8');

// ⚠ À protéger par l'authentification Omsy : c'est le compte connecté qui doit lancer la connexion.
$ref = null;
if (isset($_GET['ref'])) {
	if (!__Tiktok->valid_ref((string) $_GET['ref'])) {
		http_response_code(400);
		echo json_encode(['error' => 'Paramètre ref invalide']);
		exit;
	}
	$ref = (string) $_GET['ref'];
}

echo json_encode(['url' => __Tiktok->auth_url($ref)]);