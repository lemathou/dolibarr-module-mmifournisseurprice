# CDC — Refonte pages & menus (RM1800)

Module `mmifournisseurprice` (Dolibarr v19.0-mmi). Objectif : rendre l'outil
« Tarifs Fournisseur » navigable et opérationnel (accueil de pilotage, import
guidé, filtres), sans toucher au moteur d'ingestion déjà en place.

**Statut au 2026-07-21** — révisé après l'audit du 21/07. Le suivi détaillé, ticket par
ticket avec les preuves, est dans **`docs/taches/SUIVI-CDC.md`** ; ce fichier reste la
spécification, pas le tableau de bord.

T0 ✅ · T1 ✅ · T2 ✅ · **T3 ⚠️** (livré ; le critère PDF n'a été vérifié que le 21/07, et il a
révélé un défaut corrigé par `2e0ac42`) · **T4 ⚠️** (2 axes de rubrique sur 3 : la gamme
manque) · T5 ✅ · **T6 ⚠️** (livré, mais les critères d'acceptation étaient **sur-déclarés** :
le garde-fou ne tenait que sur le chemin cron et le veto d'antériorité n'existait pas —
corrigé le 21/07 par `1577c60`).

⚠️ **Ne pas mettre en production** avant C1 et C3 du suivi (migration de schéma absente ; le
cron clôturerait un lot partiellement rapproché).

Décisions produit (validées Yann, 2026-06-16) :
- **Import** : aperçu (parse → échantillon + compteurs) **puis** validation avant écriture.
- **Rubrique** = trois axes cumulables : catégorie produit Dolibarr **+** famille
  tarifaire fournisseur **+** gamme.
- **Overview** = synthèse fournisseurs **+** derniers lots.

Rappels d'architecture (existant à réutiliser) :
- Menus déclarés dans `core/modules/modMMIFournisseurPrice.class.php` (`$this->menu[]`),
  **insérés dans `llx_menu` à l'activation** → tout changement de menu exige un
  rafraîchissement (désactiver/réactiver le module, ou `UPDATE llx_menu` ciblé en dev).
- Couverture d'un lot (SQL À jour / Obsolète / À projeter / Non rapproché / À arbitrer) :
  déjà écrite dans `mmifp_price_journal.php` → à extraire pour l'overview.
- Ingestion CLI : `scripts/mmifp_ingest.php` (crée le lot, peuple `llx_mmifp_crawl_staging`
  + `llx_mmifp_negotiated_price`). Parser : `MMIFP_GenericXlsxParser` piloté par
  `MMIFP_SupplierConfig` (XLSX) ou `parser_class` dédiée (PDF). `$parser->parse()` = générateur.
- Matching : `MMIFP_Matcher->matchBatch($batch_id)`.
- Marge / prix de vente : `MMIFP_SellPricing` ; règles dans `llx_mmifp_margin_rule` (clé `fk_categorie`).
- Famille tarifaire fournisseur : `llx_mmifp_crawl_staging.discount_category`.
- Lien produit ↔ fournisseur : `llx_product_fournisseur_price` (`fk_soc`).

Contrainte transverse : toute page protégée par
`$user->hasRight('mmifournisseurprice','ingest','read')` (lecture) /
`'write'` (écriture), token CSRF sur les POST, capture-before/restore-after sur
toute opération qui écrit des données réelles en dev.

---

## Cible — arborescence de menu (sous « Produit »)

| Entrée | Page | Action |
|---|---|---|
| **Tarifs Fournisseur** (principal) | `mmifp_overview.php` | **créer** (T2), repointer le menu |
| ↳ Ingestion fournisseurs — lignes en staging | `mmifp_staging.php` | **rétrograder** en sous-menu (T1) |
| ↳ Importer un tarif | `mmifp_upload.php` | **créer** (T3) |
| ↳ Familles & remises | `mmifp_famille_admin.php` | inchangé |
| ↳ Hausses tarifaires | `mmifp_hike_admin.php` | vérifier (T5) |
| ↳ Journal des prix | `mmifp_price_journal.php` | corrigé (T0) |
| ↳ Marges (vente) | `mmifp_margin_admin.php` | + filtres (T4) |
| ↳ Prix de vente (aperçu) | `mmifp_sell_preview.php` | + filtres (T4) |

---

## T0 — Bug : qualification du journal préfixée « FLUIDRA » — **FAIT**

**État : corrigé et commité (`59dda62`).** Conservé ici pour traçabilité.
`MMIFP_PriceJournal::buildLabel()` préfixait toute qualification par le littéral
`FLUIDRA` (vestige mono-fournisseur) → JM/POOLSTAR/HYDRALIANS… affichés « FLUIDRA 2026 ».
Correctif : `buildLabel($item, $supplierName)`, nom résolu+caché par
`MMIFP_Projector::supplierName()`. Backfill des 126 lignes déjà journalisées effectué.

---

## T1 — Rétrograder le staging + restructurer le menu

**Objectif** : « Tarifs Fournisseur » n'ouvre plus directement la liste staging ;
elle devient un sous-menu explicite.

**Détail** :
- Dans le descripteur, repointer l'entrée principale `leftmenu=mmifp_supplier_tariffs`
  vers `mmifp_overview.php` (T2), et ajouter **en première sous-entrée**
  `leftmenu=mmifp_ingestion` → `mmifp_staging.php`, titre « Ingestion fournisseurs — lignes en staging ».
- Renuméroter les `position` pour garder l'ordre du tableau cible.
- Procédure de rafraîchissement `llx_menu` à documenter dans le ticket (dev + prod).

**Critères d'acceptation** :
- Le clic sur « Tarifs Fournisseur » ouvre l'overview, pas le staging.
- Le staging reste accessible via le nouveau sous-menu, sans régression.

---

## T2 — Page overview « Tarifs Fournisseur »

**Objectif** : page d'accueil de pilotage = synthèse par fournisseur **+** derniers lots.

**Détail** :
- **Bloc 1 — Synthèse fournisseurs** : une ligne par fournisseur ayant des lots.
  Colonnes : nom, nb de lots, date du dernier tarif ingéré, couverture agrégée
  (À jour / Obsolète / À projeter / Non rapproché / À arbitrer), liens directs
  (journal du dernier lot, hausses, staging filtré).
  → réutiliser la requête de couverture de `mmifp_price_journal.php` (l'extraire
  dans un helper, ex. `MMIFP_Projector::coverage($db,$batch_id)` ou une classe dédiée,
  pour éviter la duplication).
- **Bloc 2 — Derniers lots** (tous fournisseurs) : N derniers `llx_mmifp_crawl_batch`,
  statut, nb lignes, lien « voir / projeter ».

**Critères d'acceptation** :
- Chiffres de couverture cohérents avec ceux du journal pour un même lot.
- Aucune écriture (page lecture seule).

---

## T3 — Page « Importer un tarif » (aperçu → validation)

**Objectif** : déposer un fichier fournisseur depuis l'UI, le **prévisualiser**,
puis confirmer pour lancer l'ingestion + matching.

**Détail** :
- **Refactor préalable** : extraire le cœur de `scripts/mmifp_ingest.php` dans une
  classe réutilisable `MMIFP_Ingestor` (méthodes : `previewFile()` → échantillon
  + compteurs **sans** écriture ; `ingestFile()` → crée lot + staging + negotiated).
  Le script CLI devient un simple appelant (non-régression à préserver).
- **Étape 1 (form)** : sélection fournisseur (liste = `MMIFP_SupplierConfig::codes()`),
  upload fichier, millésime, source logique. Validation extension
  (`.xlsx/.xls/.xlsm/.pdf`) + taille ; stockage via `dol_move_uploaded_file` sous
  le répertoire documents du module (jamais exécuté). PDF ⇒ dépendance `poppler-utils`.
- **Étape 2 (aperçu)** : parser le fichier stocké, afficher les N premières lignes
  (réf, désignation, catalogue, remise, **net**) + total lignes / lignes avec net /
  lignes ignorées. Bouton « Confirmer l'import » (token) référant le fichier stocké.
- **Étape 3 (validation)** : `MMIFP_Ingestor::ingestFile()` puis
  `MMIFP_Matcher->matchBatch()`. Redirection vers le journal du lot créé avec
  message de synthèse (lignes ingérées, négociées, rapprochées).

**Critères d'acceptation** :
- Un XLSX et un PDF connus produisent le même résultat que l'ingestion CLI.
- L'aperçu n'écrit rien en base ; l'annulation à l'étape 2 ne laisse aucun lot.
- Extension/taille hors bornes → refus explicite.

**Points à trancher (dev)** : purge des fichiers uploadés non confirmés ;
comportement si le code fournisseur n'a pas de config (message clair).

---

## T4 — Filtres « fournisseur » + « rubrique » sur Marges & Aperçu prix de vente

**Objectif** : filtrer `mmifp_margin_admin.php` et `mmifp_sell_preview.php` par
fournisseur et par rubrique. Rubrique = **3 axes cumulables** : catégorie produit
Dolibarr, famille tarifaire fournisseur (`staging.discount_category`), gamme.

**Détail — `mmifp_sell_preview.php`** (liste de produits) :
- Filtre **fournisseur** : jointure `llx_product_fournisseur_price` (`fk_soc`).
- Filtre **catégorie Dolibarr** : jointure `llx_categorie_product`.
- Filtre **famille tarifaire** : via le staging/journal lié au produit
  (`discount_category`).
- Filtres combinables (ET), conservés dans l'URL/pagination.

**Détail — `mmifp_margin_admin.php`** (coefficients par catégorie) :
- La page n'a **pas d'axe fournisseur** natif (règles par `fk_categorie`).
  → Filtre **rubrique/catégorie** = recherche sur le libellé catégorie (simple).
  → Filtre **fournisseur** : à cadrer — proposition = restreindre la liste aux
  catégories contenant au moins un produit du fournisseur sélectionné. **À valider.**

**Gamme** : préciser la source (candidats : périmètre `GAMME` des hausses
`llx_mmifp_supplier_hike`, ou attribut staging). **À définir avant implé.**

**Critères d'acceptation** :
- Chaque filtre, seul et combiné, restreint correctement la liste.
- Les compteurs de synthèse (haut de page) reflètent le filtre actif.

---

## T5 — Saisie manuelle des hausses — **à vérifier (probablement déjà OK)**

**Constat** : `mmifp_hike_admin.php` propose déjà l'ajout manuel d'une règle de
hausse (bloc « Ajouter une règle » : date d'effet, périmètre Défaut/Gamme/Famille,
code, taux %, libellé → insert `llx_mmifp_supplier_hike`, source « (saisie admin) »).

**Action** : valider l'ergonomie avec Yann. Si suffisant → ticket fermé.
Sinon, préciser le manque (accès plus direct, validation, etc.).

---

## T6 — Provenance par date d'application + projection auto programmée (cron) — **FAIT**

**Objectif** : remplacer le millésime (année) par une **date d'application** précise de la
grille (deux grilles d'une même année se distinguent), et permettre une **projection
automatique** opt-in le jour J (anticiper les hausses).

**Décisions (Yann, 2026-06-16)** : (1) le cron ne projette que les **lignes déjà
rapprochées** (REPLACE_STALE) ; (2) **un seul chemin** — l'import ne projette jamais, le cron
applique (passé/jour même sous 24 h, futur le jour J) ; (3) **protéger les retouches
manuelles** : si le prix vif a divergé de ce que l'outil a écrit, le cron saute et signale.

**Réalisé** :
- Schéma : `batch.auto_apply` + `batch.auto_applied_at` ; `price_application.effective_date`
  (provenance). Backfill depuis `valid_year`. `valid_year` conservé en dérivé/legacy.
- `MMIFP_Projector` : provenance par **date** (REPLACE_STALE compare les dates) ;
  **garde-fou retouche manuelle** (`status='protected'` + flag staging `needs_review`) ;
  `coverage()` par date ; `applyScheduledGrids()` (cron quotidien, run unique via
  `auto_applied_at`, charge un admin si `$user` vide) ; `fingerprint()` = provenance chaîne.
- Chaîne : upload (date d'application + case auto, jamais de projection à l'import) ; journal
  (panneau « programmation de la grille ») ; overview (colonnes date + état auto) ;
  cron déclaré (`MMIFournisseurPriceUtils::applyScheduledGrids`, actif) + CLI
  `scripts/mmifp_apply_scheduled.php` (rattrapage/test).

**Déploiement** : réactiver le module en prod pour enregistrer le job cron (comme le menu).

**Critères d'acceptation** — révisés au 2026-07-21, la première évaluation était trop
généreuse :
- ✅ application fraîche (grille plus récente)
- ✅ idempotence (même date → saute)
- ⚠️→✅ garde-fou (prix divergé intact + signalé) : **ne tenait que sur le chemin cron**. La
  fiche de revue unitaire le contournait entièrement (`$policy` omise), et le court-circuit
  par empreinte ne consultait jamais le prix réel. Corrigé le 21/07 (`1577c60`).
- ✅ run unique — mais `auto_applied_at` est posé même en cas d'erreur ou de lot
  partiellement rapproché (tâche C3, non corrigée).
- ❌ **manquant à l'origine** : « une grille plus ancienne ne doit pas écraser une plus
  récente ». Ce cas n'avait jamais été testé, et il était cassé. Corrigé le 21/07.

**Leçon** : les deux tests joués ne vérifiaient que des cas devant réussir. Un garde-fou se
teste en vérifiant qu'il **refuse**.

## Découpage / séquencement conseillé

1. **T1 + T2** (menu + overview) — quick win de navigation.
2. **T3** (upload) — le plus gros ; dépend du refactor `MMIFP_Ingestor`.
3. **T4** (filtres) — indépendant, parallélisable.
4. **T5** — vérification, coût quasi nul.

Hors-scope de ce CDC (déjà au backlog RM1800) : rationalisation millésime FLUIDRA,
hausses ASCOMAT/NEXTPOOL/SCP, autres PDF, réconciliation fournisseurs ACWA/FILTRINOV.

---

## T7 — Correctifs d'audit (2026-07-21) — **à faire**

Voir `docs/AUDIT-2026-07-21.md` pour le détail vérifié de chaque constat et l'ordre de
correction. Résumé du périmètre : veto d'antériorité REPLACE_STALE, `$policy` obligatoire,
`SUPPLIER_REF` scopé au fournisseur, `num()` qui échoue au lieu de dégrader, migration de
schéma, CSRF, clé de provenance unique, cohérence des compteurs.

**Ne pas réactiver le module en prod avant C1 + C3** (migration de schéma absente ; le cron
clôturerait un lot partiellement rapproché).

## T8 — Documentation utilisateur & aide interactive — **à cadrer**

Demandé par Yann le 2026-07-21. Objectif : que l'outil soit utilisable sans accompagnement.

Pistes à arbitrer avec lui avant de coder :
- **Aide contextuelle in-app** : bulles Dolibarr (`$form->textwithpicto`) sur les notions
  métier non évidentes — date d'application vs millésime, REPLACE_STALE, « retouche manuelle
  protégée », familles de remise, statuts de couverture (À jour / Obsolète / À projeter /
  Non rapproché / À arbitrer).
- **Guide de la page d'import** : rappeler la chaîne (aperçu → validation → rapprochement →
  projection) et ce que chaque étape écrit ou n'écrit pas.
- **Mode opératoire par fournisseur** : où trouver le fichier, quel archétype de grille
  (net direct / catalogue×remise / hausse seule / PDF), quels pièges connus.
- **Support** : page d'aide dédiée dans le module, ou documentation Nextcloud liée depuis
  l'UI, ou les deux.

Dépendance : à rédiger **après** T7, sinon la documentation décrirait un comportement qui va
changer (notamment la projection et les garde-fous).
