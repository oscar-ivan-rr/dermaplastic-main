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
