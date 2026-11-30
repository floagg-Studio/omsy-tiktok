<?php
class Tiktok {
	const API          = 'https://open.tiktokapis.com/v2';
	const AUTH         = 'https://www.tiktok.com/v2/auth/authorize/';
	const SCOPES       = 'user.info.basic,video.list';
	const VIDEO_FIELDS = 'id,title,video_description,duration,cover_image_url,share_url,embed_link,create_time,view_count,like_count,comment_count,share_count';

	function __construct() {
		define('__Tiktok', $this);
	}

	private function cfg() {
		return __OmsyMain->__Applications->tiktok; // ->key ->secret ->redirect ->ttl_videos (ex: 600)
	}

	private function redis(): Redis {
		return __OmsyRedis;
	}

	function http(string $method, string $url, array $headers = [], ?string $body = null): array {
		$respHeaders = [];
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_TIMEOUT        => 8,
			CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$respHeaders) {
				$p = explode(':', $h, 2);
				if (count($p) === 2) $respHeaders[strtolower(trim($p[0]))] = trim($p[1]);
				return strlen($h);
			},
		]);
		if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		$res  = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		return [$code, $res ? json_decode($res, true) : null, $respHeaders];
	}

	/** open_id TikTok : identifiant propre à votre application (lettres, chiffres, - et _) */
	function valid_open_id(string $id): bool {
		return (bool) preg_match('/^[A-Za-z0-9_-]{10,128}$/', $id);
	}

	/** Référence libre (ex: id du compte Omsy) renvoyée au retour de la connexion */
	function valid_ref(string $ref): bool {
		return (bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', $ref);
	}

	/* ------------------------------------------------------------------ */
	/*  Stockage des tokens (Redis par défaut)                            */
	/*  Le refresh token vit 365 jours : si votre Redis n'est pas         */
	/*  persistant (AOF/RDB), branchez ces 3 méthodes sur la base Omsy.   */
	/* ------------------------------------------------------------------ */

	function token_load(string $openId): ?array {
		$v = $this->redis()->get("tiktok:token:$openId");
		return $v === false ? null : json_decode($v, true);
	}

	function token_save(string $openId, array $t): void {
		$this->redis()->setex("tiktok:token:$openId", max(60, $t['refresh_exp'] - time()), json_encode($t));
	}

	function token_delete(string $openId): void {
		$this->redis()->del("tiktok:token:$openId", "tiktok:profile:$openId");
	}

	/** Le créateur a-t-il connecté son compte ? */
	function connected(string $openId): bool {
		return $this->valid_open_id($openId) && $this->token_load($openId) !== null;
	}

	/** Déconnexion : révoque le token chez TikTok (best effort) puis supprime tout côté Omsy */
	function disconnect(string $openId): void {
		if (!$this->valid_open_id($openId)) return;
		if ($t = $this->token_load($openId)) {
			$this->http('POST', self::API . '/oauth/revoke/', [
				'Content-Type: application/x-www-form-urlencoded',
			], http_build_query([
				'client_key'    => (string) $this->cfg()->key,
				'client_secret' => (string) $this->cfg()->secret,
				'token'         => $t['access'],
			]));
		}
		$this->token_delete($openId);
	}

	/* ------------------------------------------------------------------ */
	/*  OAuth (Login Kit)                                                 */
	/* ------------------------------------------------------------------ */

	/** URL de connexion TikTok à ouvrir pour le créateur. $ref est renvoyé au callback. */
	function auth_url(?string $ref = null): string {
		$state = bin2hex(random_bytes(16));
		$this->redis()->setex("tiktok:state:$state", 600, json_encode(['ref' => $ref]));

		return self::AUTH . '?' . http_build_query([
			'client_key'    => (string) $this->cfg()->key,
			'scope'         => self::SCOPES,
			'response_type' => 'code',
			'redirect_uri'  => (string) $this->cfg()->redirect,
			'state'         => $state,
		]);
	}

	/** Appel à /v2/oauth/token/ (authorization_code ou refresh_token) */
	function token_request(array $params): array {
		return $this->http('POST', self::API . '/oauth/token/', [
			'Content-Type: application/x-www-form-urlencoded',
			'Cache-Control: no-cache',
		], http_build_query($params + [
			'client_key'    => (string) $this->cfg()->key,
			'client_secret' => (string) $this->cfg()->secret,
		]));
	}

	private function store_tokens(string $openId, array $d, ?string $oldRefresh = null): void {
		$this->token_save($openId, [
			'access'      => $d['access_token'],
			'refresh'     => $d['refresh_token'] ?? $oldRefresh,
			'access_exp'  => time() + (int) ($d['expires_in'] ?? 86400),
			'refresh_exp' => time() + (int) ($d['refresh_expires_in'] ?? 31536000),
		]);
	}

	/**
	 * Retour de TikTok après autorisation.
	 * Retourne le profil du créateur, ou ['error' => ..., 'status' => HTTP].
	 */
	function handle_callback(string $code, string $state): array {
		if ($code === '' || !preg_match('/^[a-f0-9]{32}$/', $state)) {
			return ['error' => 'Paramètres invalides', 'status' => 400];
		}

		$r      = $this->redis();
		$key    = "tiktok:state:$state";
		$stored = $r->get($key);
		if ($stored === false) return ['error' => 'State invalide ou expiré', 'status' => 400];
		$r->del($key); // usage unique (anti-CSRF / anti-rejeu)
		$ref = json_decode($stored, true)['ref'] ?? null;

		[$c, $d] = $this->token_request([
			'grant_type'   => 'authorization_code',
			'code'         => $code,
			'redirect_uri' => (string) $this->cfg()->redirect,
		]);
		if ($c !== 200 || empty($d['access_token']) || empty($d['open_id'])) {
			return ['error' => 'Erreur API TikTok', 'status' => 502];
		}

		// Le créateur peut décocher des permissions sur l'écran de consentement
		if (strpos(',' . ($d['scope'] ?? '') . ',', ',video.list,') === false) {
			return ['error' => 'Autorisation video.list manquante', 'status' => 400];
		}

		$openId = $d['open_id'];
		$this->store_tokens($openId, $d);

		$profile = $this->get_profile($openId, true);
		return [
			'connected' => true,
			'openId'    => $openId,
			'name'      => $profile['name'] ?? null,
			'avatar'    => $profile['avatar'] ?? null,
			'ref'       => $ref,
		];
	}

	/** Retourne un access token valide (refresh auto + verrou anti-rafale) */
	function get_valid_token(string $openId, bool $force = false): ?string {
		$t = $this->token_load($openId);
		if (!$t) return null;

		if (!$force && $t['access_exp'] > time() + 300) return $t['access'];

		if ($t['refresh_exp'] <= time() || empty($t['refresh'])) {
			$this->token_delete($openId); // reconnexion nécessaire
			return null;
		}

		// Un seul process renouvelle, les autres patientent
		$r    = $this->redis();
		$lock = "tiktok:lock:$openId";
		if (!$r->set($lock, 1, ['nx', 'ex' => 10])) {
			usleep(300000);
			$t = $this->token_load($openId);
			return ($t && $t['access_exp'] > time() + 60) ? $t['access'] : null;
		}

		[$code, $data] = $this->token_request([
			'grant_type'    => 'refresh_token',
			'refresh_token' => $t['refresh'],
		]);
		$r->del($lock);

		if ($code !== 200 || empty($data['access_token'])) {
			// Refresh token révoqué ou expiré : le créateur doit se reconnecter
			if (($data['error'] ?? '') === 'invalid_grant') $this->token_delete($openId);
			return null;
		}

		$this->store_tokens($openId, $data, $t['refresh']);
		return $data['access_token'];
	}

	/* ------------------------------------------------------------------ */
	/*  Display API                                                       */
	/* ------------------------------------------------------------------ */

	/** Appel authentifié, avec retry automatique (token renouvelé) sur 401 */
	function api(string $method, string $endpoint, string $openId, array $query = [], ?array $json = null): array {
		$url = self::API . $endpoint . ($query ? '?' . http_build_query($query) : '');

		for ($try = 0; $try < 2; $try++) {
			$token = $this->get_valid_token($openId, $try === 1);
			if (!$token) return [401, null, []];

			$headers = ['Authorization: Bearer ' . $token];
			$body    = null;
			if ($json !== null) {
				$headers[] = 'Content-Type: application/json; charset=UTF-8';
				$body      = json_encode($json);
			}

			$res = $this->http($method, $url, $headers, $body);
			if ($res[0] !== 401 && ($res[1]['error']['code'] ?? 'ok') !== 'access_token_invalid') return $res;
		}
		return $res;
	}

	/** Profil du créateur (nom + avatar), caché 1 h */
	function get_profile(string $openId, bool $fresh = false): ?array {
		if (!$this->valid_open_id($openId)) return null;

		$r   = $this->redis();
		$key = "tiktok:profile:$openId";
		if (!$fresh && ($cached = $r->get($key)) !== false) return json_decode($cached, true);

		[$code, $data] = $this->api('GET', '/user/info/', $openId, ['fields' => 'open_id,avatar_url,display_name']);
		$u = $data['data']['user'] ?? null;
		if ($code !== 200 || !$u) return null;

		$out = ['name' => $u['display_name'] ?? null, 'avatar' => $u['avatar_url'] ?? null];
		$r->setex($key, 3600, json_encode($out));
		return $out;
	}

	/**
	 * Dernières vidéos publiées par un créateur connecté, les plus récentes d'abord.
	 * Retourne [] si aucune vidéo, null en cas d'erreur API, de token invalide ou d'open_id invalide.
	 */
	function get_videos(string $openId, int $count = 4): ?array {
		if (!$this->valid_open_id($openId)) return null;

		$count = max(1, min(10, $count));
		$r     = $this->redis();
		$key   = "tiktok:videos:$openId:$count";

		if (($cached = $r->get($key)) !== false) return json_decode($cached, true);

		[$code, $data] = $this->api('POST', '/video/list/', $openId, ['fields' => self::VIDEO_FIELDS], ['max_count' => $count]);
		if ($code !== 200 || ($data['error']['code'] ?? '') !== 'ok') return null;

		$out = [];
		foreach (($data['data']['videos'] ?? []) as $v) {
			$out[] = $this->format_video($v);
			if (count($out) >= $count) break;
		}

		// Les miniatures (cover_image_url) expirent : on garde un TTL court
		$r->setex($key, (int) ($this->cfg()->ttl_videos ?? 600), json_encode($out));
		return $out;
	}

	private function format_video(array $v): array {
		return [
			'id'          => $v['id'],
			'url'         => isset($v['share_url']) ? strtok($v['share_url'], '?') : null, // sans les paramètres utm
			'title'       => $v['title'] ?? '',
			'description' => $v['video_description'] ?? '',
			'publishedAt' => isset($v['create_time']) ? gmdate('Y-m-d\TH:i:s\Z', (int) $v['create_time']) : null,
			'thumbnail'   => $v['cover_image_url'] ?? null,
			'duration'    => isset($v['duration']) ? (int) $v['duration'] : null, // secondes
			'views'       => isset($v['view_count'])    ? (int) $v['view_count']    : null,
			'likes'       => isset($v['like_count'])    ? (int) $v['like_count']    : null,
			'comments'    => isset($v['comment_count']) ? (int) $v['comment_count'] : null,
			'shares'      => isset($v['share_count'])   ? (int) $v['share_count']   : null,
			'embed'       => $v['embed_link'] ?? null,
		];
	}
}