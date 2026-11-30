# omsy-tiktok

Module **TikTok** pour la plateforme Omsy (floagg Studio) : connexion du compte d'un créateur (OAuth) et récupération de ses **dernières vidéos publiées** via la Display API officielle, avec cache Redis.

Équivalent partiel de `omsy-twitch` / `omsy-youtube`, adapté aux contraintes de TikTok.

## Ce qui est (et n'est pas) possible

La Display API de TikTok ne lit que **les comptes qui ont autorisé votre application**. On ne peut pas interroger une chaîne quelconque par son @pseudo.

| Fonction                       | Twitch / YouTube | TikTok                              |
|--------------------------------|------------------|-------------------------------------|
| Lire un compte public au hasard| oui              | **non** (le créateur doit se connecter) |
| Dernières vidéos               | oui              | oui, pour les comptes connectés     |
| Statut « en direct »           | oui              | **non** : aucune API officielle     |

Le statut live n'est pas inclus : il n'existe pas d'endpoint officiel. Les solutions existantes reposent sur des scrapers tiers (endpoints non documentés, souvent payants, fragiles et contraires aux conditions d'utilisation de TikTok).

## Fonctionnalités

- Connexion du créateur via **Login Kit** (OAuth 2.0), `state` anti-CSRF à usage unique
- Dernières vidéos publiées (4 par défaut, 10 max) : titre, légende, lien, date, miniature, durée, vues, likes, commentaires, partages, lien d'embed
- Renouvellement automatique du token (access token ~24 h, refresh token ~365 j), **verrou anti-rafale** et retry sur 401
- Détection de la révocation : si le créateur retire l'accès, le compte repasse « non connecté »
- Vérification que la permission `video.list` a bien été accordée
- Cache des vidéos et du profil

## Structure

```
omsy-tiktok/
├── main.php              # Classe Tiktok (OAuth, tokens, Display API, cache)
└── api/
    ├── prm.json          # Méthodes HTTP autorisées par route
    └── v1/
        ├── connect.php   # URL de connexion TikTok
        ├── callback.php  # Retour OAuth (redirect URI)
        └── videos.php    # Dernières vidéos d'un compte connecté
```

## Prérequis

- PHP avec l'extension `curl`
- **Redis** (extension `phpredis`), exposé via `__OmsyRedis`
- Le noyau Omsy (`__OmsyMain`)
- Une application sur le [TikTok Developer Portal](https://developers.tiktok.com/) avec les produits **Login Kit** et **Display API**, les scopes `user.info.basic` et `video.list`, et une **redirect URI** HTTPS enregistrée. L'application doit être approuvée par TikTok pour fonctionner avec des comptes autres que les vôtres.

## Configuration

Renseignez `__OmsyMain->__Applications->tiktok` :

```xml
<applications>
	<tiktok>
		<key>client_key</key>
		<secret>client_secret</secret>
		<redirect>https://votre-domaine/v1/callback</redirect>
		<ttl_videos>600</ttl_videos>
	</tiktok>
</applications>
```

| Clé          | Description                                                        |
|--------------|--------------------------------------------------------------------|
| `key`        | Client key de l'application                                        |
| `secret`     | Client secret (à ne jamais exposer côté client)                    |
| `redirect`   | Redirect URI, identique à celle enregistrée sur TikTok             |
| `ttl_videos` | Durée du cache des vidéos en secondes (défaut : `600`)             |

## Utilisation

### 1. Connecter un créateur

```
POST v1/connect[?ref=<votre_id_interne>]
→ { "url": "https://www.tiktok.com/v2/auth/authorize/?..." }
```

Redirigez le créateur vers `url`. Après son consentement, TikTok le renvoie sur `v1/callback`, qui enregistre les tokens et répond :

```json
{
  "connected": true,
  "openId": "-000xxxxxxxxxxxxxxxxxxxxxxxx",
  "name": "Mon pseudo",
  "avatar": "https://...",
  "ref": "votre_id_interne"
}
```

**Conservez `openId`** et rattachez-le à votre utilisateur Omsy (le paramètre `ref` sert à cela). C'est l'identifiant à passer à `v1/videos`.

### 2. Lire les dernières vidéos

```
POST v1/videos?id=<openId>[&count=4]
```

```json
{
  "videos": [
    {
      "id": "7080213458555737986",
      "url": "https://www.tiktok.com/@pseudo/video/7080213458555737986",
      "title": "Titre",
      "description": "Légende de la vidéo",
      "publishedAt": "2026-01-01T18:00:00Z",
      "thumbnail": "https://...",
      "duration": 23,
      "views": 12345,
      "likes": 800,
      "comments": 42,
      "shares": 17,
      "embed": "https://www.tiktok.com/static/profile-video?id=..."
    }
  ]
}
```

| Code | Réponse                              | Signification                                      |
|------|--------------------------------------|----------------------------------------------------|
| 400  | `Paramètre id invalide`              | `id` absent / mal formé                            |
| 400  | `Paramètre count invalide (1 à 10)`  | `count` hors limites                               |
| 404  | `Compte non connecté`                | Jamais connecté, ou accès révoqué / expiré         |
| 502  | `Erreur API TikTok`                  | Échec de l'appel                                   |

Codes de `v1/callback` : `400` (autorisation refusée, `state` invalide ou expiré, permission `video.list` manquante) et `502` (échec de l'échange du code).

### Via PHP

```php
$url    = __Tiktok->auth_url('mon_user_42');       // lien de connexion
$videos = __Tiktok->get_videos($openId, 4);         // 4 dernières vidéos
$me     = __Tiktok->get_profile($openId);           // nom + avatar
__Tiktok->disconnect($openId);                      // révoque et supprime les tokens
```

## Fonctionnement du cache

| Clé Redis                    | Contenu                          | Durée                      |
|------------------------------|----------------------------------|----------------------------|
| `tiktok:token:<open_id>`     | access + refresh token           | durée du refresh token     |
| `tiktok:lock:<open_id>`      | Verrou de renouvellement         | 10 s                       |
| `tiktok:state:<state>`       | État OAuth (anti-CSRF)           | 10 min, usage unique       |
| `tiktok:profile:<open_id>`   | Nom + avatar                     | 1 h                        |
| `tiktok:videos:<open_id>:<n>`| Dernières vidéos                 | `ttl_videos` (600 s)       |

## Sécurité et données personnelles

- **Persistance des tokens** : le refresh token vit environ un an. Si votre Redis n'est pas persistant (AOF/RDB), les créateurs devront se reconnecter après un redémarrage. Pour éviter cela, branchez `token_load` / `token_save` / `token_delete` sur la base Omsy.
- **Protégez `v1/connect`** derrière l'authentification Omsy, et ne branchez jamais `disconnect()` sur une route publique.
- Vous stockez des tokens donnés par les créateurs : informez-les, et offrez-leur une déconnexion (`disconnect()`), qui révoque l'accès chez TikTok.
- Les miniatures (`cover_image_url`) expirent : gardez un TTL de cache court.

## Licence

© floagg Studio. Tous droits réservés, sauf mention contraire.