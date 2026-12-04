# kintai-bundle-store-photos

Bundle officiel **photos de magasin** de Kintai (slug `store-photos`) : les employés habilités envoient des photos de l'espace de
vente de leur magasin, regroupées **par jour et par magasin** ; une page de suivi montre les semaines reçues et manquantes ; un
cron rappelle aux gérants qu'une semaine n'a pas de photo. Contrat `kintai` 1, révision 7.

## Fonctionnement

- **Envoi** (`/extensions/store-photos/magasins/{id}/envoyer`) : JPEG, PNG ou WebP reconnus **sur le contenu** (jamais sur le nom ni
  le type annoncé), 10 Mo, 10 fichiers par envoi, 40 photos par jour et magasin, côtés 100 à 6000 px et 16 millions de pixels
  (contrôlés avant décodage). Chaque photo est décodée et ré-encodée par GD (WebP, sinon JPEG) : EXIF/GPS, commentaires et tout
  contenu ajouté (polyglotte JPEG + PHP) disparaissent ; l'orientation EXIF est appliquée ; le côté long est borné à 2048 px et une
  miniature de 400 px est produite. GIF et SVG sont refusés. L'envoi est tout ou rien.
- **Regroupement** : un envoi par `(magasin, jour local du magasin)` (index unique) ; les envois du même jour s'ajoutent au même
  regroupement, les notes se concatènent. Le jour est calculé côté serveur dans le fuseau du magasin.
- **Suivi** : 8 dernières semaines par magasin (début de semaine = `stores.semaine_debut`, pas avant la création du magasin) :
  *reçue*, *en cours* (avant l'échéance) ou *manquante*. Échéance : lendemain du début de semaine à 12:00 locales.
- **Cron `verifier`** (toutes les heures, heure locale par magasin) : sans photo cette semaine après l'échéance, les détenteurs de
  `store_photos.create` rattachés au magasin (rôle limité au magasin, membres actifs ; pas le rôle global) reçoivent un rappel, une
  fois par magasin et par semaine (`store_photos_rappels`, unique). Si l'envoi échoue, la réservation est levée et l'échec remonté.
- **Suppression** : une photo ou tout l'envoi du jour (droit `delete` du magasin). Base d'abord, fichiers ensuite ; une panne de
  suppression de fichier est journalisée sans bloquer. Un envoi sans photo disparaît.

## Permissions (`store_photos`)

| Action | Effet |
|---|---|
| `view` | suivi, photos, détail ; entrée de menu ; la fonction de magasin `photos` |
| `create` | envoyer des photos ; **reçoit les rappels** (rôle limité au magasin, membre actif) |
| `delete` | supprimer une photo ou un envoi |

Chaque droit s'évalue **dans le magasin concerné** (le middleware du noyau ne dit que « détenu quelque part ») : magasin hors
périmètre (`view` ou `create`) ou inconnu = **404 identique** ; droit d'action manquant = 403.

## Fichiers : sécurité

Disque privé `local` de l'organisation par la façade `Storage`, chemin `store-photos/{magasin}/{envoi}/{jeton 32 hex}[-m].{webp|jpg}`.
La base ne garde que le jeton (validé par expression régulière avant tout accès disque) ; le nom du client n'est ni utilisé ni gardé.
Une photo ne se sert que par `GET /images/{id}/{grande|miniature}` : authentifié, magasin relu en base, 404 hors périmètre,
`Content-Type` fixe, `X-Content-Type-Options: nosniff`, `Cross-Origin-Resource-Policy: same-origin`, cache privé revalidé (ETag).
Rien n'est publié sur le disque `public`.

## Écarts avec le noyau (à lire)

1. **Pas de service de fichiers dans le contrat.** Le noyau a une route authentifiée, un disque privé par organisation et un
   ré-encodage GD pour les avatars (docs/dev.md), mais ces classes sont réservées à l'application. Le bundle utilise donc
   `Storage::disk('local')` (nom du disque **écrit en dur**) et son propre ré-encodage (`ImagePhoto`), avec les mêmes règles.
2. **`fonctionsMagasin()` est déclarée sans effet visible** : aucun écran du noyau n'affiche les fonctions de magasin, et
   `FonctionMagasin` n'a ni lien ni état par magasin. L'accès passe par l'entrée de menu du bundle et les droits par magasin.
3. **Destinataires des rappels** (classe `Destinataires`) : détenteurs de la clé selon `DetenteursMagasin` du contrat (révision 7,
   rôle du magasin ou rôle global) **et** membres actifs du magasin (`store_user`). Écart assumé : un propriétaire à rôle global
   qui est aussi membre actif du magasin reçoit désormais les rappels de ce magasin (avant : rôle limité au magasin
   uniquement). Un détenteur non membre du magasin n'en reçoit pas.
4. **L'en-tête `Content-Security-Policy` des images est écrasé** par le middleware CSP global du noyau (constaté en activation) :
   la CSP de page s'applique ; `nosniff` et le type fixe restent la défense.

## Non porté (par rapport à l'ancien bundle)

- Rétention : archive ZIP après N jours, purge différée, notification d'archivage aux owners, réglages
  `photo_retention_days` / `photo_cleanup_delay`.
- Rotation manuelle, carrousel JavaScript, envoi AJAX, GIF.
- Réglages par magasin (jour et heure du rappel, activation par magasin / `storeFeature`) : constantes du bundle.
- Journal d'activité et webhooks du noyau, API REST, reprise des anciennes données et des fichiers de l'ancien `storage/uploads/img`.
- Archive et envoi par e-mail.
- Pas de GD : l'envoi est refusé avec un message (l'extension est requise, comme pour les avatars).

## Développement

```bash
../kintai-app/vendor/bin/phpunit                                     # tests du bundle (autoload de l'application hôte)
../kintai-app/vendor/bin/pint --test --config ../kintai-app/pint.json
```

`tests/bootstrap.php` lit `KINTAI_APP_PATH` (par défaut `../Kintai-app`). Les tests utilisent un mini-conteneur Illuminate, SQLite en
mémoire et un disque temporaire ; l'intégration (activation par organisation, envoi HTTP réel) est vérifiée dans l'application.

## Analyse statique

PHPStan niveau 6, sans baseline (config `phpstan.neon`, extension larastan de l'application hôte). Depuis la racine du bundle :

```
KINTAI_APP_PATH=D:/audri/Xamp/htdocs/kintai-app ../kintai-app/vendor/bin/phpstan analyse -c phpstan.neon --no-progress --memory-limit=1G
```
