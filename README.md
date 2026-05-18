# Grizmow API v2 (Bearer)

API REST JSON utilisée par l'app Flutter. Coexiste avec l'API v1 du site web.

## Déploiement

1. Exécuter `sql/schema_v2.sql` dans phpMyAdmin (crée la table `api_tokens`).
2. Uploader tout le dossier `api/v2/` sur l'hébergement.
3. Vérifier que `mod_rewrite` et `mod_headers` sont actifs (InfinityFree : OK par défaut).
4. Tester : `GET https://grizmow.free.nf/api/v2/auth/me` → doit renvoyer `{"error":"Token manquant"}`.

## Authentification

Toutes les routes (sauf `/auth/register` et `/auth/login`) attendent :

```
Authorization: Bearer <token>
```

## Routes

| Méthode | Chemin | Body | Description |
|---|---|---|---|
| POST | `/auth/register` | `{username,email,password,device?}` | Crée un user + retourne token |
| POST | `/auth/login` | `{identifier,password,device?}` | Login |
| POST | `/auth/logout` | — | Révoque le token courant |
| GET  | `/auth/me` | — | Infos user |
| GET  | `/animals` | — | Liste des animaux |
| POST | `/animals` | `{name,avatar_emoji,...}` | Crée un animal |
| PATCH| `/animals/{id}` | champs partiels | Met à jour |
| DELETE | `/animals/{id}` | — | Supprime (cascade) |
| GET  | `/animals/{id}/today` | — | `{animal,stats,timeline}` du jour |
| GET  | `/animals/{id}/history?days=N` | — | Totaux journaliers |
| POST | `/animals/{id}/meals` | `{type,amount,occurred_at?}` | Ajoute repas |
| POST | `/animals/{id}/water` | `{amount,occurred_at?}` | Ajoute eau |
| GET/POST | `/animals/{id}/weights` | `{weight,occurred_at?}` | Liste / ajoute pesée |
| GET/POST | `/animals/{id}/notes` | `{body,occurred_at?}` | Liste / ajoute note |
| DELETE | `/meals/{id}` `/water/{id}` `/weights/{id}` `/notes/{id}` | — | Supprime (vérifie ownership) |
