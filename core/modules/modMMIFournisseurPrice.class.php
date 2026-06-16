<?php
/* Copyright (C) 2004-2018  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2018-2019  Nicolas ZABOURI         <info@inovea-conseil.com>
 * Copyright (C) 2019-2020  Frédéric France         <frederic.france@netlogic.fr>
 * Copyright (C) 2022 Moulin Mathieu <contact@iprospective.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * 	\defgroup   mmifournisseurprice     Module MMIFournisseurPrice
 *  \brief      MMIFournisseurPrice module descriptor.
 *
 *  \file       htdocs/mmifournisseurprice/core/modules/modMMIFournisseurPrice.class.php
 *  \ingroup    mmifournisseurprice
 *  \brief      Description and activation file for module MMIFournisseurPrice
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 *  Description and activation class for module MMIFournisseurPrice
 */
class modMMIFournisseurPrice extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;
		$this->db = $db;

		// Id for module (must be unique).
		// Use here a free id (See in Home -> System information -> Dolibarr for list of used modules id).
		$this->numero = 437808; // TODO Go on page https://wiki.dolibarr.org/index.php/List_of_modules_id to reserve an id number for your module

		// Key text used to identify module (for permissions, menus, etc...)
		$this->rights_class = 'mmifournisseurprice';

		// Family can be 'base' (core modules),'crm','financial','hr','projects','products','ecm','technic' (transverse modules),'interface' (link with external tools),'other','...'
		// It is used to group modules by family in module setup page
		$this->family = "products";

		// Module position in the family on 2 digits ('01', '10', '20', ...)
		$this->module_position = '90';

		// Gives the possibility for the module, to provide his own family info and position of this family (Overwrite $this->family and $this->module_position. Avoid this)
		//$this->familyinfo = array('myownfamily' => array('position' => '01', 'label' => $langs->trans("MyOwnFamily")));
		// Module label (no space allowed), used if translation string 'ModuleMMIFournisseurPriceName' not found (MMIFournisseurPrice is name of module).
		$this->name = preg_replace('/^mod/i', '', get_class($this));

		// Module description, used if translation string 'ModuleMMIFournisseurPriceDesc' not found (MMIFournisseurPrice is name of module).
		$this->description = "MMIFournisseurPriceDescription";
		// Used only if file README.md and README-LL.md not found.
		$this->descriptionlong = "MMIFournisseurPriceDescription";

		// Author
		$this->editor_name = 'Mathieu Moulin iProspective (MMI)';
		$this->editor_url = 'https://iprospective.fr/';

		// Possible values for version are: 'development', 'experimental', 'dolibarr', 'dolibarr_deprecated' or a version string like 'x.y.z'
		$this->version = '1.0';
		// Url to the file with your last numberversion of this module
		//$this->url_last_version = 'http://www.example.com/versionmodule.txt';

		// Key used in llx_const table to save module status enabled/disabled (where MMIFOURNISSEURPRICE is value of property name of module in uppercase)
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);

		// Name of image file used for this module.
		// If file is in theme/yourtheme/img directory under name object_pictovalue.png, use this->picto='pictovalue'
		// If file is in module/img directory under name object_pictovalue.png, use this->picto='pictovalue@module'
		// To use a supported fa-xxx css style of font awesome, use this->picto='xxx'
		$this->picto = 'logo@mmifournisseurprice';

		// Define some features supported by module (triggers, login, substitutions, menus, css, etc...)
		$this->module_parts = array(
			// Set this to 1 if module has its own trigger directory (core/triggers)
			'triggers' => 1,
			// Set this to 1 if module has its own login method file (core/login)
			'login' => 0,
			// Set this to 1 if module has its own substitution function file (core/substitutions)
			'substitutions' => 0,
			// Set this to 1 if module has its own menus handler directory (core/menus)
			'menus' => 0,
			// Set this to 1 if module overwrite template dir (core/tpl)
			'tpl' => 0,
			// Set this to 1 if module has its own barcode directory (core/modules/barcode)
			'barcode' => 0,
			// Set this to 1 if module has its own models directory (core/modules/xxx)
			'models' => 0,
			// Set this to 1 if module has its own printing directory (core/modules/printing)
			'printing' => 0,
			// Set this to 1 if module has its own theme directory (theme)
			'theme' => 0,
			// Set this to relative path of css file if module has its own css file
			'css' => array(
				//    '/mmifournisseurprice/css/mmifournisseurprice.css.php',
			),
			// Set this to relative path of js file if module must load a js on all pages
			'js' => array(
				//   '/mmifournisseurprice/js/mmifournisseurprice.js.php',
			),
			// Set here all hooks context managed by module. To find available hook context, make a "grep -r '>initHooks(' *" on source code. You can also set hook context to 'all'
			'hooks' => array(
				'pricesuppliercard',
				'productservicelist',
				//   'data' => array(
				//       'hookcontext1',
				//       'hookcontext2',
				//   ),
				//   'entity' => '0',
			),
			// Set this to 1 if features of module are opened to external users
			'moduleforexternal' => 0,
		);

		// Data directories to create when module is enabled.
		// Example: this->dirs = array("/mmifournisseurprice/temp","/mmifournisseurprice/subdir");
		$this->dirs = array("/mmifournisseurprice/temp");

		// Config pages. Put here list of php page, stored into mmifournisseurprice/admin directory, to use to setup module.
		$this->config_page_url = array("setup.php@mmifournisseurprice");

		// Dependencies
		// A condition to hide module
		$this->hidden = false;
		// List of module class names as string that must be enabled if this module is enabled. Example: array('always1'=>'modModuleToEnable1','always2'=>'modModuleToEnable2', 'FR1'=>'modModuleToEnableFR'...)
		$this->depends = array('modMMICommon', 'modMMIShipping', 'modMMIProduct', 'modProduct', 'modFournisseur', 'modReception');
		$this->requiredby = array(); // List of module class names as string to disable if this one is disabled. Example: array('modModuleToDisable1', ...)
		$this->conflictwith = array(); // List of module class names as string this module is in conflict with. Example: array('modModuleToDisable1', ...)

		// The language file dedicated to your module
		$this->langfiles = array("mmifournisseurprice@mmifournisseurprice");

		// Prerequisites
		$this->phpmin = array(5, 6); // Minimum version of PHP required by module
		$this->need_dolibarr_version = array(11, -3); // Minimum version of Dolibarr required by module

		// Messages at activation
		$this->warnings_activation = array(); // Warning to show when we activate module. array('always'='text') or array('FR'='textfr','ES'='textes'...)
		$this->warnings_activation_ext = array(); // Warning to show when we activate an external module. array('always'='text') or array('FR'='textfr','ES'='textes'...)
		//$this->automatic_activation = array('FR'=>'MMIFournisseurPriceWasAutomaticallyActivatedBecauseOfYourCountryChoice');
		//$this->always_enabled = true;								// If true, can't be disabled

		// Constants
		// List of particular constants to add when module is enabled (key, 'chaine', value, desc, visible, 'current' or 'allentities', deleteonunactive)
		// Example: $this->const=array(1 => array('MMIFOURNISSEURPRICE_MYNEWCONST1', 'chaine', 'myvalue', 'This is a constant to add', 1),
		//                             2 => array('MMIFOURNISSEURPRICE_MYNEWCONST2', 'chaine', 'myvalue', 'This is another constant to add', 0, 'current', 1)
		// );
		$this->const = array();

		// Some keys to add into the overwriting translation tables
		/*$this->overwrite_translation = array(
			'en_US:ParentCompany'=>'Parent company or reseller',
			'fr_FR:ParentCompany'=>'Maison mère ou revendeur'
		)*/

		if (!isset($conf->mmifournisseurprice) || !isset($conf->mmifournisseurprice->enabled)) {
			$conf->mmifournisseurprice = new stdClass();
			$conf->mmifournisseurprice->enabled = 0;
		}

		// Array to add new pages in new tabs
		$this->tabs = array();
		// Example:
		// $this->tabs[] = array('data'=>'objecttype:+tabname1:Title1:mylangfile@mmifournisseurprice:$user->rights->mmifournisseurprice->read:/mmifournisseurprice/mynewtab1.php?id=__ID__');  					// To add a new tab identified by code tabname1
		// $this->tabs[] = array('data'=>'objecttype:+tabname2:SUBSTITUTION_Title2:mylangfile@mmifournisseurprice:$user->rights->othermodule->read:/mmifournisseurprice/mynewtab2.php?id=__ID__',  	// To add another new tab identified by code tabname2. Label will be result of calling all substitution functions on 'Title2' key.
		// $this->tabs[] = array('data'=>'objecttype:-tabname:NU:conditiontoremove');                                                     										// To remove an existing tab identified by code tabname
		//
		// Where objecttype can be
		// 'categories_x'	  to add a tab in category view (replace 'x' by type of category (0=product, 1=supplier, 2=customer, 3=member)
		// 'contact'          to add a tab in contact view
		// 'contract'         to add a tab in contract view
		// 'group'            to add a tab in group view
		// 'intervention'     to add a tab in intervention view
		// 'invoice'          to add a tab in customer invoice view
		// 'invoice_supplier' to add a tab in supplier invoice view
		// 'member'           to add a tab in fundation member view
		// 'opensurveypoll'	  to add a tab in opensurvey poll view
		// 'order'            to add a tab in customer order view
		// 'order_supplier'   to add a tab in supplier order view
		// 'payment'		  to add a tab in payment view
		// 'payment_supplier' to add a tab in supplier payment view
		// 'product'          to add a tab in product view
		// 'propal'           to add a tab in propal view
		// 'project'          to add a tab in project view
		// 'stock'            to add a tab in stock view
		// 'thirdparty'       to add a tab in third party view
		// 'user'             to add a tab in user view

		// Dictionaries
		$this->dictionaries = array();
		/* Example:
		$this->dictionaries=array(
			'langs'=>'mmifournisseurprice@mmifournisseurprice',
			// List of tables we want to see into dictonnary editor
			'tabname'=>array(MAIN_DB_PREFIX."table1", MAIN_DB_PREFIX."table2", MAIN_DB_PREFIX."table3"),
			// Label of tables
			'tablib'=>array("Table1", "Table2", "Table3"),
			// Request to select fields
			'tabsql'=>array('SELECT f.rowid as rowid, f.code, f.label, f.active FROM '.MAIN_DB_PREFIX.'table1 as f', 'SELECT f.rowid as rowid, f.code, f.label, f.active FROM '.MAIN_DB_PREFIX.'table2 as f', 'SELECT f.rowid as rowid, f.code, f.label, f.active FROM '.MAIN_DB_PREFIX.'table3 as f'),
			// Sort order
			'tabsqlsort'=>array("label ASC", "label ASC", "label ASC"),
			// List of fields (result of select to show dictionary)
			'tabfield'=>array("code,label", "code,label", "code,label"),
			// List of fields (list of fields to edit a record)
			'tabfieldvalue'=>array("code,label", "code,label", "code,label"),
			// List of fields (list of fields for insert)
			'tabfieldinsert'=>array("code,label", "code,label", "code,label"),
			// Name of columns with primary key (try to always name it 'rowid')
			'tabrowid'=>array("rowid", "rowid", "rowid"),
			// Condition to show each dictionary
			'tabcond'=>array($conf->mmifournisseurprice->enabled, $conf->mmifournisseurprice->enabled, $conf->mmifournisseurprice->enabled)
		);
		*/

		// Boxes/Widgets
		// Add here list of php file(s) stored in mmifournisseurprice/core/boxes that contains a class to show a widget.
		$this->boxes = array(
			//  0 => array(
			//      'file' => 'mmifournisseurpricewidget1.php@mmifournisseurprice',
			//      'note' => 'Widget provided by MMIFournisseurPrice',
			//      'enabledbydefaulton' => 'Home',
			//  ),
			//  ...
		);

		// Cronjobs (List of cron jobs entries to add when module is enabled)
		// unit_frequency must be 60 for minute, 3600 for hour, 86400 for day, 604800 for week
		$langs->load('mmifournisseurprice@mmifournisseurprice');
		$this->cronjobs = array(
			0 => array(
				'label' => $langs->trans('MMIFournPriceCronUpdateCostPricePropal'),
				'jobtype' => 'method',
				'class' => '/mmifournisseurprice/class/mmifournisseurpriceutils.class.php',
				'objectname' => 'MMIFournisseurPriceUtils',
				'method' => 'updateCostPricePropal',
				'parameters' => '',
				'comment' => 'Update Propal Cost Price',
				'frequency' => 1,
				'unitfrequency' => 86400,
				'status' => 0,
				'test' => '$conf->mmifournisseurprice->enabled',
				'priority' => 50,
			),
			// RM1800 : projection automatique des grilles cochees "auto" a leur date d'effet.
			1 => array(
				'label' => 'Tarifs fournisseur : projection auto des grilles programmées',
				'jobtype' => 'method',
				'class' => '/mmifournisseurprice/class/mmifournisseurpriceutils.class.php',
				'objectname' => 'MMIFournisseurPriceUtils',
				'method' => 'applyScheduledGrids',
				'parameters' => '',
				'comment' => 'Applique les grilles fournisseur a date d\'effet atteinte (opt-in)',
				'frequency' => 1,
				'unitfrequency' => 86400,
				'status' => 1,
				'test' => '$conf->mmifournisseurprice->enabled',
				'priority' => 55,
			),
		);
		// Example: $this->cronjobs=array(
		//    0=>array('label'=>'My label', 'jobtype'=>'method', 'class'=>'/dir/class/file.class.php', 'objectname'=>'MyClass', 'method'=>'myMethod', 'parameters'=>'param1, param2', 'comment'=>'Comment', 'frequency'=>2, 'unitfrequency'=>3600, 'status'=>0, 'test'=>'$conf->mmifournisseurprice->enabled', 'priority'=>50),
		//    1=>array('label'=>'My label', 'jobtype'=>'command', 'command'=>'', 'parameters'=>'param1, param2', 'comment'=>'Comment', 'frequency'=>1, 'unitfrequency'=>3600*24, 'status'=>0, 'test'=>'$conf->mmifournisseurprice->enabled', 'priority'=>50)
		// );

		// Permissions provided by this module
		$this->rights = array();
		$r = 0;

		// Pipeline d'ingestion tarifs fournisseurs (RM1800)
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1); // 43780801
		$this->rights[$r][1] = "Consulter l'ingestion des tarifs fournisseurs (staging, matching)";
		$this->rights[$r][4] = 'ingest';
		$this->rights[$r][5] = 'read';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1); // 43780802
		$this->rights[$r][1] = "Gerer l'ingestion (matching, creation produit, projection tarif)";
		$this->rights[$r][4] = 'ingest';
		$this->rights[$r][5] = 'write';
		$r++;

		// Add here entries to declare new permissions
		/* BEGIN MODULEBUILDER PERMISSIONS */
		/*
		$this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1); // Permission id (must not be already used)
		$this->rights[$r][1] = 'Read objects of MMIFournisseurPrice'; // Permission label
		$this->rights[$r][4] = 'myobject';
		$this->rights[$r][5] = 'read'; // In php code, permission will be checked by test if ($user->rights->mmifournisseurprice->myobject->read)
		$r++;
		$this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1); // Permission id (must not be already used)
		$this->rights[$r][1] = 'Create/Update objects of MMIFournisseurPrice'; // Permission label
		$this->rights[$r][4] = 'myobject';
		$this->rights[$r][5] = 'write'; // In php code, permission will be checked by test if ($user->rights->mmifournisseurprice->myobject->write)
		$r++;
		$this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1); // Permission id (must not be already used)
		$this->rights[$r][1] = 'Delete objects of MMIFournisseurPrice'; // Permission label
		$this->rights[$r][4] = 'myobject';
		$this->rights[$r][5] = 'delete'; // In php code, permission will be checked by test if ($user->rights->mmifournisseurprice->myobject->delete)
		$r++;
		*/
		/* END MODULEBUILDER PERMISSIONS */

		// Main menu entries to add
		$this->menu = array();
		$r = 0;

		// Pipeline d'ingestion tarifs fournisseurs (RM1800) : entree sous Produit.
		// L'accueil est la page de pilotage (overview) ; le staging est une sous-entree.
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products',
			'type'     => 'left',
			'titre'    => 'Tarifs Fournisseur',
			'mainmenu' => 'products',
			'leftmenu' => 'mmifp_supplier_tariffs',
			'url'      => '/custom/mmifournisseurprice/mmifp_overview.php',
			'langs'    => 'mmifournisseurprice@mmifournisseurprice',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmifournisseurprice->enabled',
			'perms'    => '$user->rights->mmifournisseurprice->ingest->read',
			'target'   => '',
			'user'     => 2,
		);

		// Sous-entree : ingestion fournisseurs (lignes en staging)
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=mmifp_supplier_tariffs',
			'type'     => 'left',
			'titre'    => 'Ingestion fournisseurs',
			'mainmenu' => 'products',
			'leftmenu' => 'mmifp_ingestion',
			'url'      => '/custom/mmifournisseurprice/mmifp_staging.php',
			'langs'    => 'mmifournisseurprice@mmifournisseurprice',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmifournisseurprice->enabled',
			'perms'    => '$user->rights->mmifournisseurprice->ingest->read',
			'target'   => '',
			'user'     => 2,
		);

		// Sous-entree : import guide d'un nouveau tarif (apercu puis validation)
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=mmifp_supplier_tariffs',
			'type'     => 'left',
			'titre'    => 'Importer un tarif',
			'mainmenu' => 'products',
			'leftmenu' => 'mmifp_upload',
			'url'      => '/custom/mmifournisseurprice/mmifp_upload.php',
			'langs'    => 'mmifournisseurprice@mmifournisseurprice',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmifournisseurprice->enabled',
			'perms'    => '$user->rights->mmifournisseurprice->ingest->write',
			'target'   => '',
			'user'     => 2,
		);

		// Sous-entree : administration des familles & remises
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=mmifp_supplier_tariffs',
			'type'     => 'left',
			'titre'    => 'Familles &amp; remises',
			'mainmenu' => 'products',
			'leftmenu' => 'mmifp_familles',
			'url'      => '/custom/mmifournisseurprice/mmifp_famille_admin.php',
			'langs'    => 'mmifournisseurprice@mmifournisseurprice',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmifournisseurprice->enabled',
			'perms'    => '$user->rights->mmifournisseurprice->ingest->read',
			'target'   => '',
			'user'     => 2,
		);

		// Sous-entree : administration des hausses tarifaires
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=mmifp_supplier_tariffs',
			'type'     => 'left',
			'titre'    => 'Hausses tarifaires',
			'mainmenu' => 'products',
			'leftmenu' => 'mmifp_hausses',
			'url'      => '/custom/mmifournisseurprice/mmifp_hike_admin.php',
			'langs'    => 'mmifournisseurprice@mmifournisseurprice',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmifournisseurprice->enabled',
			'perms'    => '$user->rights->mmifournisseurprice->ingest->read',
			'target'   => '',
			'user'     => 2,
		);

		// Sous-entree : journal des prix + couverture des baremes
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=mmifp_supplier_tariffs',
			'type'     => 'left',
			'titre'    => 'Journal des prix',
			'mainmenu' => 'products',
			'leftmenu' => 'mmifp_journal',
			'url'      => '/custom/mmifournisseurprice/mmifp_price_journal.php',
			'langs'    => 'mmifournisseurprice@mmifournisseurprice',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmifournisseurprice->enabled',
			'perms'    => '$user->rights->mmifournisseurprice->ingest->read',
			'target'   => '',
			'user'     => 2,
		);

		// Sous-entree : regles de marge (coef de vente)
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=mmifp_supplier_tariffs',
			'type'     => 'left',
			'titre'    => 'Marges (vente)',
			'mainmenu' => 'products',
			'leftmenu' => 'mmifp_marges',
			'url'      => '/custom/mmifournisseurprice/mmifp_margin_admin.php',
			'langs'    => 'mmifournisseurprice@mmifournisseurprice',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmifournisseurprice->enabled',
			'perms'    => '$user->rights->mmifournisseurprice->ingest->read',
			'target'   => '',
			'user'     => 2,
		);

		// Sous-entree : apercu prix de vente suggeres
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=mmifp_supplier_tariffs',
			'type'     => 'left',
			'titre'    => 'Prix de vente (aperçu)',
			'mainmenu' => 'products',
			'leftmenu' => 'mmifp_sell_preview',
			'url'      => '/custom/mmifournisseurprice/mmifp_sell_preview.php',
			'langs'    => 'mmifournisseurprice@mmifournisseurprice',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmifournisseurprice->enabled',
			'perms'    => '$user->rights->mmifournisseurprice->ingest->read',
			'target'   => '',
			'user'     => 2,
		);

		// Add here entries to declare new menus
		/* BEGIN MODULEBUILDER TOPMENU
		$this->menu[$r++] = array(
			'fk_menu'=>'', // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type'=>'top', // This is a Top menu entry
			'titre'=>'ModuleMMIFournisseurPriceName',
			'prefix' => img_picto('', $this->picto, 'class="paddingright pictofixedwidth valignmiddle"'),
			'mainmenu'=>'mmifournisseurprice',
			'leftmenu'=>'',
			'url'=>'/mmifournisseurprice/mmifournisseurpriceindex.php',
			'langs'=>'mmifournisseurprice@mmifournisseurprice', // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position'=>1000 + $r,
			'enabled'=>'$conf->mmifournisseurprice->enabled', // Define condition to show or hide menu entry. Use '$conf->mmifournisseurprice->enabled' if entry must be visible if module is enabled.
			'perms'=>'1', // Use 'perms'=>'$user->rights->mmifournisseurprice->myobject->read' if you want your menu with a permission rules
			'target'=>'',
			'user'=>2, // 0=Menu for internal users, 1=external users, 2=both
		);
		*/
		/* END MODULEBUILDER TOPMENU */
		/* BEGIN MODULEBUILDER LEFTMENU MYOBJECT
		$this->menu[$r++]=array(
			'fk_menu'=>'fk_mainmenu=mmifournisseurprice',      // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type'=>'left',                          // This is a Top menu entry
			'titre'=>'MyObject',
			'prefix' => img_picto('', $this->picto, 'class="paddingright pictofixedwidth valignmiddle"'),
			'mainmenu'=>'mmifournisseurprice',
			'leftmenu'=>'myobject',
			'url'=>'/mmifournisseurprice/mmifournisseurpriceindex.php',
			'langs'=>'mmifournisseurprice@mmifournisseurprice',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position'=>1000+$r,
			'enabled'=>'$conf->mmifournisseurprice->enabled',  // Define condition to show or hide menu entry. Use '$conf->mmifournisseurprice->enabled' if entry must be visible if module is enabled.
			'perms'=>'$user->rights->mmifournisseurprice->myobject->read',			                // Use 'perms'=>'$user->rights->mmifournisseurprice->level1->level2' if you want your menu with a permission rules
			'target'=>'',
			'user'=>2,				                // 0=Menu for internal users, 1=external users, 2=both
		);
		$this->menu[$r++]=array(
			'fk_menu'=>'fk_mainmenu=mmifournisseurprice,fk_leftmenu=myobject',	    // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type'=>'left',			                // This is a Left menu entry
			'titre'=>'List_MyObject',
			'mainmenu'=>'mmifournisseurprice',
			'leftmenu'=>'mmifournisseurprice_myobject_list',
			'url'=>'/mmifournisseurprice/myobject_list.php',
			'langs'=>'mmifournisseurprice@mmifournisseurprice',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position'=>1000+$r,
			'enabled'=>'$conf->mmifournisseurprice->enabled',  // Define condition to show or hide menu entry. Use '$conf->mmifournisseurprice->enabled' if entry must be visible if module is enabled. Use '$leftmenu==\'system\'' to show if leftmenu system is selected.
			'perms'=>'$user->rights->mmifournisseurprice->myobject->read',			                // Use 'perms'=>'$user->rights->mmifournisseurprice->level1->level2' if you want your menu with a permission rules
			'target'=>'',
			'user'=>2,				                // 0=Menu for internal users, 1=external users, 2=both
		);
		$this->menu[$r++]=array(
			'fk_menu'=>'fk_mainmenu=mmifournisseurprice,fk_leftmenu=myobject',	    // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type'=>'left',			                // This is a Left menu entry
			'titre'=>'New_MyObject',
			'mainmenu'=>'mmifournisseurprice',
			'leftmenu'=>'mmifournisseurprice_myobject_new',
			'url'=>'/mmifournisseurprice/myobject_card.php?action=create',
			'langs'=>'mmifournisseurprice@mmifournisseurprice',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position'=>1000+$r,
			'enabled'=>'$conf->mmifournisseurprice->enabled',  // Define condition to show or hide menu entry. Use '$conf->mmifournisseurprice->enabled' if entry must be visible if module is enabled. Use '$leftmenu==\'system\'' to show if leftmenu system is selected.
			'perms'=>'$user->rights->mmifournisseurprice->myobject->write',			                // Use 'perms'=>'$user->rights->mmifournisseurprice->level1->level2' if you want your menu with a permission rules
			'target'=>'',
			'user'=>2,				                // 0=Menu for internal users, 1=external users, 2=both
		);
		END MODULEBUILDER LEFTMENU MYOBJECT */
		// Exports profiles provided by this module
		$r = 1;
		/* BEGIN MODULEBUILDER EXPORT MYOBJECT */
		/*
		$langs->load("mmifournisseurprice@mmifournisseurprice");
		$this->export_code[$r]=$this->rights_class.'_'.$r;
		$this->export_label[$r]='MyObjectLines';	// Translation key (used only if key ExportDataset_xxx_z not found)
		$this->export_icon[$r]='myobject@mmifournisseurprice';
		// Define $this->export_fields_array, $this->export_TypeFields_array and $this->export_entities_array
		$keyforclass = 'MyObject'; $keyforclassfile='/mmifournisseurprice/class/myobject.class.php'; $keyforelement='myobject@mmifournisseurprice';
		include DOL_DOCUMENT_ROOT.'/core/commonfieldsinexport.inc.php';
		//$this->export_fields_array[$r]['t.fieldtoadd']='FieldToAdd'; $this->export_TypeFields_array[$r]['t.fieldtoadd']='Text';
		//unset($this->export_fields_array[$r]['t.fieldtoremove']);
		//$keyforclass = 'MyObjectLine'; $keyforclassfile='/mmifournisseurprice/class/myobject.class.php'; $keyforelement='myobjectline@mmifournisseurprice'; $keyforalias='tl';
		//include DOL_DOCUMENT_ROOT.'/core/commonfieldsinexport.inc.php';
		$keyforselect='myobject'; $keyforaliasextra='extra'; $keyforelement='myobject@mmifournisseurprice';
		include DOL_DOCUMENT_ROOT.'/core/extrafieldsinexport.inc.php';
		//$keyforselect='myobjectline'; $keyforaliasextra='extraline'; $keyforelement='myobjectline@mmifournisseurprice';
		//include DOL_DOCUMENT_ROOT.'/core/extrafieldsinexport.inc.php';
		//$this->export_dependencies_array[$r] = array('myobjectline'=>array('tl.rowid','tl.ref')); // To force to activate one or several fields if we select some fields that need same (like to select a unique key if we ask a field of a child to avoid the DISTINCT to discard them, or for computed field than need several other fields)
		//$this->export_special_array[$r] = array('t.field'=>'...');
		//$this->export_examplevalues_array[$r] = array('t.field'=>'Example');
		//$this->export_help_array[$r] = array('t.field'=>'FieldDescHelp');
		$this->export_sql_start[$r]='SELECT DISTINCT ';
		$this->export_sql_end[$r]  =' FROM '.MAIN_DB_PREFIX.'myobject as t';
		//$this->export_sql_end[$r]  =' LEFT JOIN '.MAIN_DB_PREFIX.'myobject_line as tl ON tl.fk_myobject = t.rowid';
		$this->export_sql_end[$r] .=' WHERE 1 = 1';
		$this->export_sql_end[$r] .=' AND t.entity IN ('.getEntity('myobject').')';
		$r++; */
		/* END MODULEBUILDER EXPORT MYOBJECT */

		// Imports profiles provided by this module
		$r = 1;
		/* BEGIN MODULEBUILDER IMPORT MYOBJECT */
		/*
		 $langs->load("mmifournisseurprice@mmifournisseurprice");
		 $this->export_code[$r]=$this->rights_class.'_'.$r;
		 $this->export_label[$r]='MyObjectLines';	// Translation key (used only if key ExportDataset_xxx_z not found)
		 $this->export_icon[$r]='myobject@mmifournisseurprice';
		 $keyforclass = 'MyObject'; $keyforclassfile='/mmifournisseurprice/class/myobject.class.php'; $keyforelement='myobject@mmifournisseurprice';
		 include DOL_DOCUMENT_ROOT.'/core/commonfieldsinexport.inc.php';
		 $keyforselect='myobject'; $keyforaliasextra='extra'; $keyforelement='myobject@mmifournisseurprice';
		 include DOL_DOCUMENT_ROOT.'/core/extrafieldsinexport.inc.php';
		 //$this->export_dependencies_array[$r]=array('mysubobject'=>'ts.rowid', 't.myfield'=>array('t.myfield2','t.myfield3')); // To force to activate one or several fields if we select some fields that need same (like to select a unique key if we ask a field of a child to avoid the DISTINCT to discard them, or for computed field than need several other fields)
		 $this->export_sql_start[$r]='SELECT DISTINCT ';
		 $this->export_sql_end[$r]  =' FROM '.MAIN_DB_PREFIX.'myobject as t';
		 $this->export_sql_end[$r] .=' WHERE 1 = 1';
		 $this->export_sql_end[$r] .=' AND t.entity IN ('.getEntity('myobject').')';
		 $r++; */
		/* END MODULEBUILDER IMPORT MYOBJECT */
	}

	/**
	 *  Function called when module is enabled.
	 *  The init function add constants, boxes, permissions and menus (defined in constructor) into Dolibarr database.
	 *  It also creates data directories
	 *
	 *  @param      string  $options    Options when enabling module ('', 'noboxes')
	 *  @return     int             	1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		global $conf, $langs;

		$result = $this->_load_tables('/mmifournisseurprice/sql/');
		if ($result < 0) {
			return -1; // Do not activate module if error 'not allowed' returned when loading module SQL queries (the _load_table run sql with run_sql with the error allowed parameter set to 'default')
		}

		// Create extrafields during init
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);

		// Supplier price
		// Supplier shipping price
        $extrafields->addExtraField('shipping_calculated_price', $langs->trans('Extrafield_product_supplier_calculated_shipping_price'), 'price', 100, "20,5", 'product_fournisseur_price', 0, 0, '', "", 1, '', 1, $langs->trans('ExtrafieldToolTip_product_supplier_shipping_price'), '', $conf->entity, 'mmifournisseurprice@mmifournisseurprice', '$conf->mmifournisseurprice->enabled && $conf->global->MMIFOURNISSEURPRICE_AUTOCALCULATE_ORDERS');

		// Product
		// calculated shipping cost
        $extrafields->addExtraField('shipping_calculated_cost_price', $langs->trans('Extrafield_product_shipping_calculated_cost_price'), 'price', 60, "20,5", 'product', 0, 0, '', "", 1, '', 1, $langs->trans('ExtrafieldToolTip_product_shipping_calculated_cost_price'), '', $conf->entity, 'mmifournisseurprice@mmifournisseurprice', '$conf->mmifournisseurprice->enabled && $conf->global->MMIFOURNISSEURPRICE_AUTOCALCULATE');

		// Supplier
		// Validity date
        $extrafields->addExtraField('validity_date', $langs->trans('Extrafield_supplier_prices_validity_date'), 'date', 100, "", 'societe', 0, 0, '', "", 1, '', 1, $langs->trans('ExtrafieldToolTip_supplier_prices_validity_date'), '', $conf->entity, 'mmifournisseurprice@mmifournisseurprice', '$conf->mmifournisseurprice->enabled && $conf->global->MMIFOURNISSEURPRICE_VALIDITY_DATE');
        $extrafields->addExtraField('franco_type', $langs->trans('Extrafield_supplier_franco_type'), 'select', 100, "", 'societe', 0, 0, '', ['1'=>'Palettes', '2'=>'Montant'], 1, '', 1, $langs->trans('ExtrafieldToolTip_supplier_franco_type'), '', $conf->entity, 'mmifournisseurprice@mmifournisseurprice', '$conf->mmifournisseurprice->enabled && $conf->global->MMIFOURNISSEURPRICE_FRANCO');
        $extrafields->addExtraField('franco_value', $langs->trans('Extrafield_supplier_franco_value'), 'double', 100, "10,2", 'societe', 0, 0, '', "", 1, '', 1, $langs->trans('ExtrafieldToolTip_supplier_franco_value'), '', $conf->entity, 'mmifournisseurprice@mmifournisseurprice', '$conf->mmifournisseurprice->enabled && $conf->global->MMIFOURNISSEURPRICE_FRANCO');
        $extrafields->addExtraField('dt_deb_ope_fourn', $langs->trans('Extrafield_dt_deb_ope_fourn'), 'date', 105, "", 'propal', 0, 0, '', "", 1, '', 1, '', '', $conf->entity, 'mmifournisseurprice@mmifournisseurprice', '$conf->mmifournisseurprice->enabled');
        $extrafields->addExtraField('dt_fin_ope_fourn', $langs->trans('Extrafield_dt_fin_ope_fourn'), 'date', 110, "", 'propal', 0, 0, '', "", 1, '', 1, '', '', $conf->entity, 'mmifournisseurprice@mmifournisseurprice', '$conf->mmifournisseurprice->enabled');

		// Permissions
		$this->remove($options);

		$sql = array();

		return $this->_init($sql, $options);
	}

	/**
	 *  Function called when module is disabled.
	 *  Remove from database constants, boxes and permissions from Dolibarr database.
	 *  Data directories are not deleted
	 *
	 *  @param      string	$options    Options when enabling module ('', 'noboxes')
	 *  @return     int                 1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
