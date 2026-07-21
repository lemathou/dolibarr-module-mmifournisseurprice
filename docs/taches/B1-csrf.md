# B1 — CSRF absente de bout en bout

**Statut** : À faire · **Priorité** : P1

## Ce qui est cassé (trois faits vérifiés)
1. `MAIN_SECURITY_CSRF_WITH_TOKEN = 0` en base → le bloc CSRF du cœur (`main.inc.php:553`)
   est sauté, **y compris en POST**. Les champs `token` des formulaires sont décoratifs.
2. Aucune validation de jeton dans le module (grep exhaustif : pas de `checkToken`).
3. Aucune page ne teste `REQUEST_METHOD` → toutes les actions d'écriture sont déclenchables
   en simple GET.

## Scénario
`mmifp_price_journal.php:56-58` sélectionne d'office le lot le plus récent quand aucun n'est
passé. Un `<img src="…/mmifp_price_journal.php?action=project_batch">` sur une page tierce,
chargé par un utilisateur habilité, projette les prix d'achat réels. Sans interaction.

À relativiser : ERP interne, exploitation nécessite un utilisateur authentifié et habilité.

## Cible
- `define('CSRFCHECK_WITH_TOKEN', 1)` **avant** l'inclusion du cœur dans chaque page — seul
  mécanisme indépendant de la config globale.
- Refuser les actions d'écriture reçues en GET.
- Éventuellement remettre `MAIN_SECURITY_CSRF_WITH_TOKEN` à 3 côté instance (décision Yann,
  impacte tout Dolibarr, pas seulement ce module).

## Note
Pattern préexistant dans tout le module — pas une régression du chantier T0..T6, mais
reproduit par les pages T3/T6.

## Critère de fin
Une action d'écriture appelée en GET, ou en POST sans jeton valide, est refusée.

## Journal
- 2026-07-21 — identifié par l'audit, configuration confirmée en base.
