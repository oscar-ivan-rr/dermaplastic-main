<?php
/**
 * Helpers de descuento TakePOS.
 *
 * Las campañas de promo suelen "restaurar" al descuento base antes de recalcular.
 * Eso pisaba un 0% (u otro %) puesto a mano. Usar estos helpers al reactivar promos.
 */

/**
 * Descuento base de un producto (temp_discount / desc_max / cliente).
 *
 * @param Product $prod
 * @param float   $customerRemise
 * @return float
 */
function takepos_product_base_discount($prod, $customerRemise = 0)
{
	if (!empty($prod->temp_discount) && (float) $prod->temp_discount != 0) {
		return (float) $prod->temp_discount;
	}
	if (!empty($prod->desc_max) && (float) $prod->desc_max != 0) {
		return ((float) $prod->desc_max >= 10) ? (float) $customerRemise : (float) $prod->desc_max;
	}
	return 0.0;
}

/**
 * ¿El código de promoción NO se le aplica a este producto? Los productos con descuento máximo en 0
 * (o vacío) no admiten descuento, así que el código no se les suma ni los sustituye.
 * Los servicios y las líneas libres (sin producto) siguen llevando el código.
 *
 * @param DoliDB $db
 * @param int    $fk_product
 * @return bool
 */
function takepos_promo_code_excluded($db, $fk_product)
{
	static $cache = array();
	$fk_product = (int) $fk_product;
	if ($fk_product <= 0) return false;
	if (!isset($cache[$fk_product])) {
		$cache[$fk_product] = false;
		$resql = $db->query("SELECT fk_product_type, desc_max FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".$fk_product);
		if ($resql && ($obj = $db->fetch_object($resql))) {
			$cache[$fk_product] = ((int) $obj->fk_product_type != 1 && (float) $obj->desc_max == 0);
		}
	}
	return $cache[$fk_product];
}

/**
 * Códigos de promoción fijos del PTV. Son reutilizables (no viven en llx_takepos_promo_code).
 *  - PROMO01 .. PROMO10: suman 1% .. 10% al descuento que ya trae cada línea.
 *  - PROMO30, PROMO35, PROMO40: ignoran el descuento de las líneas y dejan todo el ticket en ese %.
 *
 * @param string $code Código en mayúsculas
 * @return array|null  array('discount' => float, 'mode' => 'add'|'replace') o null si no es un código fijo
 */
function takepos_fixed_promo_code($code)
{
	$replace = array('PROMO30' => 30, 'PROMO35' => 35, 'PROMO40' => 40);
	if (isset($replace[$code])) {
		return array('discount' => (float) $replace[$code], 'mode' => 'replace');
	}
	if (preg_match('/^PROMO(0[1-9]|10)$/', (string) $code, $m)) {
		return array('discount' => (float) $m[1], 'mode' => 'add');
	}
	return null;
}

/**
 * Asegura que exista llx_takepos_promo_use: el registro de qué código de promoción se usó en cada ticket
 * (los fijos PROMOxx y los de un solo uso). Al crearla recupera los códigos de un solo uso ya cobrados.
 *
 * @param DoliDB $db
 * @param bool   $create false = solo revisa (p. ej. dentro de una transacción, donde un CREATE haría commit)
 * @return bool         true si la tabla existe
 */
function takepos_promo_use_ensure_table($db, $create = true)
{
	static $exists = false;
	if ($exists) return true;

	$resql = $db->query("SHOW TABLES LIKE '".MAIN_DB_PREFIX."takepos_promo_use'");
	if ($resql && $db->num_rows($resql) > 0) {
		$exists = true;
		return true;
	}
	if (!$create) return false;

	$sql = "CREATE TABLE IF NOT EXISTS ".MAIN_DB_PREFIX."takepos_promo_use (";
	$sql .= " rowid INT AUTO_INCREMENT NOT NULL,";
	$sql .= " fk_facture INT NOT NULL,";
	$sql .= " code VARCHAR(32) NOT NULL,";
	$sql .= " discount DOUBLE(6,2) NOT NULL,";
	$sql .= " mode VARCHAR(10) NOT NULL DEFAULT 'add',";
	$sql .= " fk_user INT NULL,";
	$sql .= " datec DATETIME NOT NULL,";
	$sql .= " PRIMARY KEY (rowid),";
	$sql .= " UNIQUE KEY uk_takepos_promo_use_facture (fk_facture),";
	$sql .= " KEY idx_takepos_promo_use_code (code)";
	$sql .= ") ENGINE=innodb";
	if (!$db->query($sql)) return false;

	$sql = "INSERT IGNORE INTO ".MAIN_DB_PREFIX."takepos_promo_use (fk_facture, code, discount, mode, datec)";
	$sql .= " SELECT fk_facture, code, discount, 'add', date_used FROM ".MAIN_DB_PREFIX."takepos_promo_code";
	$sql .= " WHERE date_used IS NOT NULL AND fk_facture IS NOT NULL";
	$db->query($sql);

	$exists = true;
	return true;
}

/**
 * Registra el código de promoción aplicado al ticket (uno por ticket: si ya había uno, se reemplaza).
 *
 * @param DoliDB $db
 * @param int    $fk_facture Id de la factura (ticket) de TakePOS
 * @param string $code
 * @param float  $discount
 * @param string $mode       'add' | 'replace'
 * @param int    $fk_user    Usuario que aplicó el código
 * @return bool
 */
function takepos_promo_use_save($db, $fk_facture, $code, $discount, $mode, $fk_user)
{
	if (!takepos_promo_use_ensure_table($db)) return false;

	$sql = "INSERT INTO ".MAIN_DB_PREFIX."takepos_promo_use (fk_facture, code, discount, mode, fk_user, datec) VALUES (";
	$sql .= ((int) $fk_facture).", '".$db->escape($code)."', ".number_format((float) $discount, 2, '.', '').",";
	$sql .= " '".$db->escape($mode)."', ".((int) $fk_user).", '".$db->idate(dol_now())."')";
	$sql .= " ON DUPLICATE KEY UPDATE code = VALUES(code), discount = VALUES(discount), mode = VALUES(mode),";
	$sql .= " fk_user = VALUES(fk_user), datec = VALUES(datec)";
	return (bool) $db->query($sql);
}

/**
 * Borra el registro del código del ticket (se quitó el código o se vació el ticket).
 *
 * @param DoliDB $db
 * @param int    $fk_facture
 * @return void
 */
function takepos_promo_use_delete($db, $fk_facture)
{
	if (!takepos_promo_use_ensure_table($db, false)) return;
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."takepos_promo_use WHERE fk_facture = ".((int) $fk_facture));
}

/**
 * ¿La línea tiene un descuento manual por debajo del base? (incluye 0%).
 * Esas líneas no deben tocarse al recomputar promos.
 *
 * @param float $currentRemise
 * @param float $baseRemise
 * @return bool
 */
function takepos_is_manual_discount_below_base($currentRemise, $baseRemise)
{
	return (float) $currentRemise < (float) $baseRemise;
}

/**
 * Asigna a cada producto una de sus categorías sin repetir categoría, cubriendo
 * el mayor número de categorías posible (emparejamiento por caminos de aumento).
 * Los productos se procesan en el orden recibido: un producto que ya tiene
 * categoría nunca la pierde por uno posterior (a lo más se cambia a otra de las
 * suyas), así que si dos compiten por la última categoría libre gana el primero.
 *
 * @param array $productCats id de producto => lista de categorías del producto
 * @return array             id de producto => categoría asignada (solo los que obtuvieron una)
 */
function takepos_assign_distinct_categories($productCats)
{
	$owner = array(); // categoría => id de producto
	foreach (array_keys($productCats) as $pid) {
		$visited = array();
		takepos_assign_category_path($pid, $productCats, $owner, $visited);
	}
	return array_flip($owner);
}

/**
 * Busca una categoría libre para $pid, moviendo de categoría a otros productos si hace falta.
 *
 * @param int|string $pid
 * @param array      $productCats
 * @param array      $owner       categoría => id de producto (se modifica)
 * @param array      $visited     categorías ya revisadas en esta búsqueda (se modifica)
 * @return bool
 */
function takepos_assign_category_path($pid, $productCats, &$owner, &$visited)
{
	foreach ($productCats[$pid] as $cat) {
		if (isset($visited[$cat])) continue;
		$visited[$cat] = true;
		if (!isset($owner[$cat]) || takepos_assign_category_path($owner[$cat], $productCats, $owner, $visited)) {
			$owner[$cat] = $pid;
			return true;
		}
	}
	return false;
}
