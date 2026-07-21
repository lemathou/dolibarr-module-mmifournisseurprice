# D — Cohérence des compteurs, statuts et couverture

**Statut** : À faire · **Priorité** : P3 · **Effet** : les écrans mentent, pas les données

Regroupe 7 points de même nature. Peut être éclaté en tâches distinctes si besoin.

- [ ] **D1** `nb_items_projected` n'est mis à jour que par le script CLI, et
  `status='PROJECTED'` n'est posé que par le cron. En base : les 13 lots sont à `MATCHED`
  alors que 9 ont des lignes projetées ; les lots 2, 4 et 9 affichent `nb_items_projected=0`.
  → Même famille que F1 : le report d'en-tête doit vivre dans `projectBatch()`.
- [ ] **D2** L'arbitrage ligne à ligne (`mmifp_staging_card.php:71,77,88`) ne recalcule jamais
  les compteurs d'en-tête. Arbitrer 18 lignes ambiguës laisse l'accueil afficher 18 ambiguës.
- [ ] **D3** `coverage()` annonce **22 « Obsolète » pour 22 lignes rigoureusement à jour**
  (lot #13), parce que `set_schedule` réécrit `b.effective_date` rétroactivement sans
  réconcilier le journal. L'écran invite alors à reprojeter — le geste qui déclenche A1.
- [x] **D4** ✅ **Fait 2026-07-21** (`1577c60`) — le court-circuit par empreinte ne regardait jamais le prix réel : une retouche
  manuelle est annoncée « déjà à jour », sans signalement.
  `MMIFP_PriceJournal::currentPrice()` existe, est documentée pour cet usage, et **n'est
  appelée nulle part** — contrôle oublié au branchement.
      → Le garde-fou retouche manuelle est remonté **avant** le raccourci par empreinte.
      Reproduit puis vérifié en dev : un prix corrigé hors outil est désormais `protected`
      et signalé (`needs_review` + motif), au lieu d'être annoncé « déjà à jour » en silence.
- [ ] **D5** L'import UI n'appelle jamais `MMIFP_Pricing::applyToBatch()`, contrairement à la
  chaîne CLI → hausses fournisseur non répercutées, journal mal qualifié
  (« catalogue » pour un net négocié). Recouvre T9.
- [ ] **D6** `mmifp_hike_admin.php` : le formulaire « recalculer » ne transmet aucune année et
  retombe sur l'année civile avec `reset=true` → un lot d'un autre millésime est vidé de ses
  prix nets et devient non projetable, **sans message d'erreur**.
- [ ] **D7** `scripts/mmifp_reconcile.php` estampille `new_price = prix observé` sans
  `effective_date` → désarme le garde-fou retouche manuelle sur tout le parc qualifié, et
  produit des empreintes non comparables (entier vs chaîne).

## Journal
- 2026-07-21 — identifiés par l'audit, D1/D3 confirmés par mesure en base.
- 2026-07-21 — D4 corrigé en même temps que A1/A2 (même bloc de code).
