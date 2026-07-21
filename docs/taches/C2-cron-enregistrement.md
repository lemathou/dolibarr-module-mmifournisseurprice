# C2 — Cron non enregistré + procédure de déploiement

**Statut** : À faire · **Priorité** : P2

## Constat
`llx_cronjob` ne contient **aucune ligne du module**, alors que le descripteur la déclare avec
`status=1` (`core/modules/modMMIFournisseurPrice.class.php:260-272`). Les `cronjobs` d'un
module Dolibarr ne sont insérés qu'à l'activation.

Conséquences :
- Le chemin « vrai ordonnanceur Dolibarr » n'a **jamais** été exercé — seul le wrapper CLI
  `scripts/mmifp_apply_scheduled.php` l'a été.
- Le lot #13 attend sa projection programmée depuis le 17/06 pendant que l'IHM affiche
  sereinement « en attente du prochain cron ».

Le contrat technique a été vérifié par lecture (`cronjob.class.php:1283` instancie
`new MMIFournisseurPriceUtils($db)`, le parent affecte `$this->db`, la méthode renvoie un int
et alimente `output`/`errors`) — correct sur le papier, non testé en conditions réelles.

## ⚠️ Ne pas réactiver le module en prod avant C1 + C3
Cela enregistrerait le cron, qui clôturerait un lot partiellement rapproché (C3), et les
colonnes T6 manqueraient (C1).

## Cible
Écrire la procédure de déploiement complète (migration, `llx_menu`, cron), puis tester le job
réellement enregistré en dev.

## Critère de fin
Le job apparaît dans `llx_cronjob`, s'exécute par l'ordonnanceur, et son résultat est lisible
dans l'écran des tâches planifiées.

## Journal
- 2026-07-21 — identifié en propre, absence confirmée en base.
