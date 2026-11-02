# Changelog — MMIFournisseurPrice (« Prix de revient amélioré »)

Module Dolibarr d'iProspective. Historique reconstruit depuis l'historique git (non tagué — organisé par date de commit).

> Le module n'a pas de versions taguées. Les entrées ci-dessous reprennent les commits réels, du plus récent au plus ancien.

## Non publié — branche `1653-dolibarr-19-to-22-clean-migration` (2026-06)
- Documentation : ajout d'un vrai `README.md` et de ce `CHANGELOG.md` (remplacement du boilerplate ModuleBuilder).
- (En cours) Nettoyage des traces ModuleBuilder, normalisation, préparation compatibilité Dolibarr v19 → v22.

## 2025-04-10
- `6c2cf60` Correction du calcul automatique des frais de transport quand `MMIFOURNISSEURPRICE_AUTOCALCULATE_ORDERS` est actif.
- `d43af5d` Ajout d'un second prix de transport manuel et correction du calcul.

## 2025-03-13
- `0e21490` Champs pour la gestion du **franco de port** (`societe.franco_type`, `societe.franco_value` + constante `MMIFOURNISSEURPRICE_FRANCO`).

## 2025-03-06
- `3bb331e` Extrafield `societe.validity_date` (date de validité de la grille fournisseur) + script CRON d'alerte e-mail (grille bientôt expirée).
- `85b9aa7` Initial commit (ré-import du dépôt — greffe d'historique).

## 2024-02-08
- `bd20fb9` Correction d'un bug de classe manquante.
- `0d1b0f4` Correction de l'usage de la remise sur prix fournisseur.

## 2024-02-01
- `058e3c5` Modification **en masse** de la remise fournisseur sur les produits + correction de la modif en masse d'augmentation du prix catalogue.

## 2023-08-11
- `27b54a5` Gestion du calcul du prix de vente & modification en masse du prix d'achat.

## 2023-07-03
- `c9f8296` Déplacement d'un extrafield vers `modMMIShipping`, qui devient une **dépendance** du module.

## 2023-06-22 / 2023-06-01
- `bc2ae3a` Ajout du dossier `sql/`.
- `726c2b4` Calcul du prix de transport et du prix de revient (`cost_price`).

## 2023-04-07
- `f22c4b1` Ajout des coûts **logistic** et **misc** comme extrafields produit, affichage sur l'onglet fournisseurs du produit, et option d'activation du **calcul automatique du `cost_price`**.
  > Note : ces extrafields (`logistic_cost_price`, `misc_cost_price`) ont par la suite migré vers la définition de `mmiproduct` (voir `c9f8296`).

## 2023-03-13 → 2023-03-21
- `7b99f50` Suppression de droits par défaut inutiles.
- `0344ea0` Numéro de module MMI.
- `325976e` Ajout des fichiers manquants.
- `5e9702c` Initialisation du module.
