# Tâches — module Tarifs Fournisseur (RM1800)

Un fichier par tâche. Chaque fiche porte un **Statut** et un **Journal** qu'on met à jour au
fur et à mesure. Le détail technique des constats est dans `../AUDIT-2026-07-21.md` ;
les fiches ici sont le suivi.

**Statuts** : `À faire` · `En cours` · `Fait` · `Bloqué` · `Abandonné`

📋 **[SUIVI-CDC.md](SUIVI-CDC.md)** — où en est **chaque exigence** du CDC et de la spec, et
**comment ça a été vérifié**. À tenir à jour en même temps que les fiches : un ticket passé à
`Fait` sans preuve de vérification est ce qui a fait passer T6 pour terminé à tort.

**Convention** : quand une tâche est terminée, passer le statut à `Fait`, dater, et noter dans
le Journal le commit et **comment ça a été vérifié** (pas seulement « fait »).

## Priorité 0 — prix d'achat faux

| # | Tâche | Statut |
|---|---|---|
| [A1](A1-veto-anteriorite.md) | REPLACE_STALE ne bloque pas une grille ancienne | **Fait** |
| [A2](A2-policy-obligatoire.md) | `$policy` optionnel : la fiche de revue court-circuite les garde-fous | **Fait** |
| [A3](A3-supplier-ref-scope.md) | `SUPPLIER_REF` rapproche sans filtre fournisseur | **Fait** |
| [A4](A4-num-echec-explicite.md) | Cellule illisible → net = catalogue silencieux | **Fait** |
| [A5](A5-cle-provenance.md) | Clé de provenance incohérente lecture/écriture | À faire |
| [A6](A6-doublons-reference.md) | Doublon de référence : écrasement silencieux | À faire |

## Priorité 1 — sécurité

| # | Tâche | Statut |
|---|---|---|
| [B1](B1-csrf.md) | CSRF absente de bout en bout | À faire |
| [B2](B2-scope-fournisseur.md) | UPDATE/DELETE sur `rowid` client sans scope | À faire |
| [B3](B3-filtre-entity.md) | Absence de filtre `entity` (latent) | À faire |

## Priorité 2 — déploiement (bloquant prod)

| # | Tâche | Statut |
|---|---|---|
| [C1](C1-migration-schema.md) | Aucune migration de schéma | À faire |
| [C2](C2-cron-enregistrement.md) | Cron non enregistré + procédure de déploiement | À faire |
| [C3](C3-auto-applied-at.md) | `auto_applied_at` posé sans consulter les erreurs | À faire |

## Priorité 3 — cohérence des écrans

| # | Tâche | Statut |
|---|---|---|
| [D](D-coherence-compteurs.md) | Compteurs, statuts et couverture (7 points) | 1/7 (D4 fait) |

## Ingestion fournisseurs (métier)

| # | Tâche | Statut |
|---|---|---|
| [E1](E1-hausses-non-chargees.md) | Hausses non chargées (4 sur 5, dates dépassées) | À faire |
| [E2](E2-fournisseurs-partiels.md) | Fournisseurs ingérés partiellement (CF GROUP, JM, HYDRALIANS, APF, POOLSTAR) | À faire |
| [E3](E3-fournisseurs-non-demarres.md) | Fournisseurs non démarrés (MOUNTFIELD, FLUIDRA/FIF, NEXTPOOL…) | À faire |

## Déploiement

| # | Tâche | Statut |
|---|---|---|
| [G1](G1-mise-en-production.md) | Mise en production (séquence complète) | Bloqué par C1/C3 |

## Chantiers

| # | Tâche | Statut |
|---|---|---|
| [T8](T8-doc-utilisateur.md) | Documentation utilisateur & aide interactive | À cadrer |
| [T9](T9-chaine-unique.md) | Refactor : fonction unique « traiter le lot » | À faire |

## Méthode (transverse — à déplacer vers le projet PM)

| # | Sujet | Statut |
|---|---|---|
| [M1](M1-methode-etapes-cdc.md) | Comment travailler les étapes d'un CDC | À affiner |

## Ouverts / à arbitrer par Yann

| # | Sujet | Statut |
|---|---|---|
| [Q1](Q1-gamme.md) | La « gamme » : 3ᵉ axe de rubrique, source à définir | À arbitrer |
| [Q2](Q2-filtre-fournisseur-margin.md) | Comportement du filtre fournisseur sur les marges | À arbitrer |
| [Q3](Q3-fiches-fournisseur.md) | Fiches ACWA / FILTRINOV créées par l'outil : à fusionner ? | À arbitrer |

## Outillage

| # | Tâche | Statut |
|---|---|---|
| [F2](F2-tests-unitaires.md) | Tests unitaires des fonctions pures (sans dépendance) | **Fait** |

## Fait

| # | Tâche | Statut |
|---|---|---|
| [F1](F1-entete-lot-matching.md) | En-tête de lot incohérent après import UI | Fait — 2026-07-21 |

---

## Périmètre couvert

Ce dossier suit **le module** (`mmifournisseurprice`, RM1800). Le cadrage amont — plan en
6 phases, inventaire des 17 fournisseurs, décisions structurantes — vit dans
`~/projects/supplier-prices/` (`spec.md`, `decisions-to-confirm.md`). Les tâches E1..E3
reprennent ici la part qui incombe au module.

Phases 3 à 6 du plan (multi-sourcing & arbitrage achat, pricing de vente dynamique + veille
concurrentielle, analyse marge × volume, décision stack) **ne sont pas encore ouvertes** et
n'ont pas de tâche ici.
