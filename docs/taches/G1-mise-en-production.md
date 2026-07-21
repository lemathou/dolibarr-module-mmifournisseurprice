# G1 — Mise en production

**Statut** : Bloqué (par C1 et C3) · **Priorité** : après P0/P2

## Séquence à respecter

1. [ ] **C1 — migration de schéma** faite et vérifiée sur une copie de la base prod.
       Sans ça, le module plante sur `Unknown column 'effective_date'`.
2. [ ] **C3 — `auto_applied_at`** corrigé. Sans ça, l'activation du cron clôture un lot
       partiellement rapproché et perd les lignes restantes.
3. [ ] **Pousser la branche** `1800-supplier-prices-import` (12 commits locaux devant origin
       au 2026-07-21) : `git -C ~/pisceen-erp/htdocs/custom/mmifournisseurprice push`
4. [ ] **Bumper le gitlink du superprojet** `pisceen-erp` vers la branche du sous-module.
       Volontairement différé jusqu'ici (décision Yann) : le `M mmifournisseurprice` dans
       `git status` du superprojet est **attendu**, ce n'est pas une anomalie.
5. [ ] **Rafraîchir `llx_menu`** : les menus déclarés dans le descripteur ne sont insérés
       qu'à l'activation. En dev, `llx_menu` a été synchronisé à la main.
6. [ ] **Réactiver le module** : c'est ce qui enregistre le job cron (cf. C2).
7. [ ] **Vérifier la constante `MMI_PRODUCT_PRODUCT_DEFAULT_SUPPLIER_UPDATE`** (module
       `mmiproduct`). Si elle vaut 1, son trigger réécrit le **fournisseur par défaut** du
       produit à chaque écriture de prix d'achat — donc à chaque projection de notre outil.
       Inactive en dev au 2026-07-21. Voir [A3](A3-supplier-ref-scope.md).
8. [ ] **Vérifier après activation** : menus présents, job dans `llx_cronjob`, colonnes T6
       présentes, une page de chaque type qui répond.

## ⚠️ État actuel
**Ne pas réactiver le module en prod.** La prod est saine précisément parce que l'outil n'y a
jamais tourné (cron non enregistré). L'activer maintenant déclencherait C1 et C3.

## Journal
- 2026-07-21 — séquence établie ; bloquée par C1/C3.
