# MMIFournisseurPrice — « Prix de revient amélioré »

Module Dolibarr (éditeur **iProspective**, GPL v3) qui enrichit la gestion fournisseurs et **calcule un prix de revient (`cost_price`) incluant le transport fournisseur**, les coûts logistiques et divers.

## Rôle

À chaque modification de prix d'achat fournisseur (ou de produit), le module peut recalculer automatiquement le `cost_price` du produit selon la formule :

```
cost_price = fourn_net + shipping_cost_price + misc_cost_price + logistic_cost_price
```

où :
- **`fourn_net`** = prix unitaire du fournisseur **le moins cher**, net de remise : `unitprice × (1 − remise_percent/100)` ;
- **`shipping_cost_price`** = frais d'acheminement (saisis, ou calculés automatiquement depuis l'historique des commandes fournisseur) ;
- **`misc_cost_price`**, **`logistic_cost_price`** = coûts divers et logistiques saisis sur le produit.

Le recalcul est **piloté par constantes** (voir Configuration) — désactivé, le module est passif.

## Dépendances

Modules requis : `modMMICommon`, `modMMIShipping`, `modMMIProduct`, `modProduct`, `modFournisseur`, `modReception`.

> ⚠️ **Couplage important** : les extrafields `logistic_cost_price`, `misc_cost_price`, `shipping_cost_price` (produit) et `shipping_price` (`product_fournisseur_price`, `commande_fournisseur`) consommés par la formule sont **définis par `mmiproduct`**, pas par ce module (héritage d'une migration de code, commit `c9f8296`). Le `cost_price` n'est donc correct que si `mmiproduct` est activé **et** que son `init()` a bien créé ces colonnes.

## Extrafields créés par CE module (`init()`)

| Élément | Extrafield | Rôle |
|---|---|---|
| `societe` | `validity_date` | date limite de validité de la grille fournisseur |
| `societe` | `franco_type`, `franco_value` | gestion du franco de commande |
| `product` | `shipping_calculated_cost_price` | frais d'acheminement calculés (historique commandes) |
| `product_fournisseur_price` | `shipping_calculated_price` | frais d'acheminement calculés par ligne fournisseur |

Certains sont conditionnés par les constantes `MMIFOURNISSEURPRICE_VALIDITY_DATE` / `_FRANCO`.

## Configuration (constantes — `admin/setup.php`)

| Constante | Type | Rôle |
|---|---|---|
| `MMIFOURNISSEURPRICE_AUTOCALCULATE` | yesno | recalcul auto du `cost_price` à la modif du prix fournisseur |
| `MMIFOURNISSEURPRICE_AUTOCALCULATE_ORDERS` | yesno | calcul auto des frais d'acheminement depuis l'historique commandes |
| `MMIFOURNISSEURPRICE_FK_PRODUCT_SHIPPING` | int | produit/service « Transport » recherché dans les commandes fournisseur |
| `MMIFOURNISSEURPRICE_DELAI` | int | fenêtre (mois) d'historique commandes pour le calcul transport (défaut 18) |
| `MMIFOURNISSEURPRICE_VALIDITY_DATE` | yesno | gestion de la date de validité des grilles |
| `MMIFOURNISSEURPRICE_VALIDITY_DATE_EMAIL_ALERT_FROM` / `_TO` | string | e-mails de l'alerte CRON « grille bientôt expirée » |
| `MMIFOURNISSEURPRICE_FRANCO` | yesno | affichage de l'option de franco |

> ⚠️ **`AUTOCALCULATE` est destructif sur l'existant** : l'activer recalcule et **écrase** les `cost_price` legacy. Sur le parc Pisceen (dump 2022), ~15 % des produits changeraient. **Ne pas activer sans dry-run.**

## Fonctionnalités

- **Triggers** (`core/triggers/…`) : `product_cost_price_calc()`, `commande_fournisseur_calc()` (transport depuis commandes), `product_ids_calc()` — actifs selon les constantes `AUTOCALCULATE*`.
- **Actions de masse** (`class/actions_mmifournisseurprice.class.php`) : mise à jour en masse du prix d'achat fournisseur et de la remise fournisseur sur une liste de produits.
- **Hooks** : `pricesuppliercard`, `productservicelist`.
- **CRON** (`scripts/fournisseur_grille_echeance.php`) : alerte e-mail pour les grilles fournisseur dont la `validity_date` arrive à échéance (28–35 jours).

## Limitations connues / à traiter

- L'extrafield `shipping_price` (sur `product_fournisseur_price` et `commande_fournisseur`), défini dans `mmiproduct`, peut être **absent en base** → warning PHP dans le trigger (composante transport = 0).
- La `validity_date` est au niveau **société** (1 date/fournisseur) — insuffisant pour les fournisseurs à entités/grilles multiples.
- Code historique (2022-2025) en cours de normalisation et de mise en compatibilité **Dolibarr v19 → v22** (branche `1653-dolibarr-19-to-22-clean-migration`).

## Prérequis cœur (fork MMI)

Ce module consomme des hooks ajoutés par le fork `19.0-mmi` :

- `ObjectExtraFields` (`product/fournisseurs.php`)

Sur un cœur Dolibarr upstream non patché, ces hooks ne sont pas appelés. Référence : `.mmi-pm/docs/migration/prerequis-coeur-modules.md` et `.mmi-pm/docs/migration/coeur-19.0-mmi.md`.


## Licence

Code : GPL v3 (voir `COPYING`). Documentation : GFDL.
