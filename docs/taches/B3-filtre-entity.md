# B3 — Absence de filtre `entity` (latent)

**Statut** : À faire · **Priorité** : P1 (latent)

## Ce qui est cassé
Les 4 tables du module portent une colonne `entity`, mais seule la liste staging
(`mmifp_staging.php:77`) la filtre. Les autres pages ne la filtrent nulle part.

Incohérence notable : `mmifp_staging_card.php:55-57` **expose et modifie** des lignes que la
liste masque.

## Portée
**Non exploitable aujourd'hui** : Multicompany n'est pas installé sur l'instance.
Devient une fuite/altération inter-société le jour où il le serait.

## Cible
Ajouter `entity IN (getEntity(...))` sur toutes les lectures et écritures du module.
**À traiter avant toute activation de Multicompany.**

## Critère de fin
Aucune requête du module ne franchit la frontière d'entité.

## Journal
- 2026-07-21 — identifié par l'audit, absence de Multicompany confirmée.
