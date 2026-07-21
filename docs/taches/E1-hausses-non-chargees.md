# E1 — Hausses fournisseurs non chargées (4 sur 5)

**Statut** : À faire · **Priorité** : métier, forte (dates déjà passées)

## État
Seule la hausse **FLUIDRA/FCF** est en base (14 règles, effet 2026-05-01 : défaut 3,5 %,
familles jusqu'à 15 %). Les quatre autres identifiées à la reconnaissance ne sont **pas
chargées**, alors que leurs dates d'effet sont **toutes dépassées** au 2026-07-21 :

| Fournisseur | Document | Date d'effet | Format |
|---|---|---|---|
| ASCOMAT | `hausse-ascomat-15-05.docx` | 15/05/2026 | DOCX |
| SCP | `HAUSSE TARIFAIRE - 1ER JUIN - SCP FRANCE.pdf` | 01/06/2026 | PDF |
| CCEI | `HAUSSE-01-07.docx` | 01/07/2026 | DOCX |
| NEXTPOOL | `hausse-nextpool.docx` | à lire | DOCX |

## Obstacle technique
**Aucun parser DOCX** dans le module (3 des 4 sont en `.docx`). Deux options :
1. Écrire un lecteur DOCX (les hausses sont des documents courts et peu structurés).
2. Saisir les règles à la main via `mmifp_hike_admin.php` (le bloc « Ajouter une règle »
   existe déjà, cf. T5) — plus rapide si le volume de règles est faible par document.

**À trancher avec Yann** : lire d'abord les 4 documents pour compter les règles. Si c'est
quelques lignes par fournisseur, la saisie manuelle est plus rentable que le parser.

## Cas particuliers
ASCOMAT et SCP n'ont **aucun tarif de base connu** — une hausse seule, sans grille sur
laquelle l'appliquer. Archétype « hausse seule » de la reconnaissance : à cadrer (sur quoi
projette-t-on ?).

## Critère de fin
Les 5 hausses sont en base avec leur date d'effet, et leur impact est visible dans l'aperçu
avant projection.

## Journal
- 2026-07-21 — état constaté en base : 14 règles FLUIDRA uniquement.
