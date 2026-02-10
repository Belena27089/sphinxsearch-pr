<?php
/**
 * Override SearchController for PrestaShop 1.7/8 with Sphinx
 * FINAL v2: Обходим Product::getProductsProperties() полностью
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchProviderInterface;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchContext;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchQuery;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchResult;

class SearchController extends SearchControllerCore
{
    public function initContent()
    {
        if ((int)Tools::getValue('dbg') === 1) {
            $q = trim((string)Tools::getValue('s', Tools::getValue('search_query', '')));
            header('Content-Type: application/json; charset=UTF-8');
            $pack = SphinxSearchHelper::getOrderedIdsWithMeta($this->context, $q, 2000);
            die(json_encode([
                'query' => $q,
                'total_collected' => count($pack['ids']),
                'top' => array_slice($pack['debug'], 0, 80),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        parent::initContent();
    }

    protected function getProductSearchQuery()
    {
        $query = parent::getProductSearchQuery();
        $search = trim((string)Tools::getValue('s', Tools::getValue('search_query', '')));
        $query->setSearchString($search);
        return $query;
    }

    protected function getProductSearchProvider()
    {
        return new SphinxProductSearchProvider($this->context);
    }
}

class SphinxProductSearchProvider implements ProductSearchProviderInterface
{
    protected $context;

    public function __construct(Context $context)
    {
        $this->context = $context;
    }

    public function runQuery(ProductSearchContext $searchContext, ProductSearchQuery $query)
    {
        $expr = trim((string)$query->getSearchString());
        $result = new ProductSearchResult();
        
        if ($expr === '') {
            $result->setProducts([]);
            $result->setTotalProductsCount(0);
            return $result;
        }

        $pack = SphinxSearchHelper::getOrderedIdsWithMeta($this->context, $expr, 5000);
        $ids = $pack['ids'];
        $total = count($ids);

        $result->setTotalProductsCount($total);

        if (!$total) {
            $result->setProducts([]);
            return $result;
        }

        $page = max(1, (int)$query->getPage());
        $perPage = max(1, (int)$query->getResultsPerPage());
        $offset = ($page - 1) * $perPage;
        $pageIds = array_slice($ids, $offset, $perPage);

        if (empty($pageIds)) {
            $result->setProducts([]);
            return $result;
        }

        // ✅ ГЛАВНОЕ: Обходим Product::getProductsProperties()
        $products = self::getSimpleProductArray($this->context, $pageIds);
        $result->setProducts($products);

        return $result;
    }

    /**
     * ✅ Минимальный массив товаров БЕЗ обработки через Product class
     */
    private static function getSimpleProductArray(Context $context, array $pageIds)
    {
        $idLang = (int)$context->language->id;
        $idShop = (int)$context->shop->id;

        $pageIds = array_values(array_filter(array_map('intval', $pageIds)));
        if (!$pageIds) {
            return [];
        }

        $idList = implode(',', $pageIds);
        $orderExpr = 'FIELD(p.id_product, ' . $idList . ')';

        $sql = "
            SELECT
                p.id_product,
                pl.name,
                pl.link_rewrite,
                p.reference,
                p.id_manufacturer,
                m.name AS manufacturer_name,
                ps.id_category_default,
                IFNULL(sa.quantity, 0) AS quantity,
                ims.id_image
            FROM `" . _DB_PREFIX_ . "product` p
            INNER JOIN `" . _DB_PREFIX_ . "product_shop` ps
                ON ps.id_product = p.id_product AND ps.id_shop = " . (int)$idShop . "
            INNER JOIN `" . _DB_PREFIX_ . "product_lang` pl
                ON pl.id_product = p.id_product AND pl.id_lang = " . (int)$idLang . " AND pl.id_shop = " . (int)$idShop . "
            LEFT JOIN `" . _DB_PREFIX_ . "stock_available` sa
                ON sa.id_product = p.id_product AND sa.id_product_attribute = 0 AND sa.id_shop = " . (int)$idShop . "
            LEFT JOIN `" . _DB_PREFIX_ . "manufacturer` m
                ON m.id_manufacturer = p.id_manufacturer
            LEFT JOIN `" . _DB_PREFIX_ . "image_shop` ims
                ON ims.id_product = p.id_product AND ims.id_shop = " . (int)$idShop . " AND ims.cover = 1
            WHERE p.id_product IN (" . $idList . ")
            ORDER BY " . $orderExpr;

        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql) ?: [];
        if (!$rows) {
            return [];
        }

        // ✅ Преобразуем БЕЗ обработки Product class
        $products = [];
        foreach ($rows as $row) {
            $products[] = [
                'id_product' => (int)$row['id_product'],
                'id_product_attribute' => 0,
                'name' => (string)$row['name'],
                'link_rewrite' => (string)$row['link_rewrite'],
                'reference' => (string)$row['reference'],
                'id_manufacturer' => (int)$row['id_manufacturer'],
                'manufacturer_name' => (string)($row['manufacturer_name'] ?? ''),
                'id_category_default' => (int)$row['id_category_default'],
                'quantity' => (int)$row['quantity'],
                'id_image' => (int)$row['id_image'],
            ];
        }

        return $products;
    }
}

class SphinxSearchHelper
{
    protected static function normNoSpace($s)
    {
        $s = Tools::strtolower((string)$s);
        $s = preg_replace('~\s+~u', '', $s);
        return $s;
    }

    public static function getOrderedIdsWithMeta(Context $context, $expr, $limitIds = 5000)
    {
        $expr = trim((string)$expr);
        if ($expr === '') {
            return ['ids' => [], 'meta' => [], 'debug' => []];
        }

        $idLang = (int)$context->language->id;
        $idShop = (int)$context->shop->id;
        $qLower = Tools::strtolower($expr);
        $qNoSp = self::normNoSpace($expr);
        $clean = preg_replace('~[^\p{L}\p{N}\s]+~u', ' ', $qLower);
        $tokens = array_values(array_filter(preg_split('~\s+~u', $clean)));

        $longTokens = [];
        $shortTokens = [];
        foreach ($tokens as $t) {
            (mb_strlen($t) >= 3) ? $longTokens[] = $t : $shortTokens[] = $t;
        }

        $candidate = [];
        $posMap = [];

        // 1) REFERENCE match
        try {
            $sqlExact = "
                SELECT DISTINCT p.id_product
                FROM `" . _DB_PREFIX_ . "product` p
                INNER JOIN `" . _DB_PREFIX_ . "product_shop` ps ON ps.id_product=p.id_product AND ps.id_shop=" . (int)$idShop . " AND ps.active=1
                LEFT JOIN `" . _DB_PREFIX_ . "product_supplier` psup ON psup.id_product=p.id_product AND psup.id_product_attribute=0
                WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LOWER(TRIM(p.reference)), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''), CHAR(160), '') = '" . pSQL($qNoSp, true) . "'
                   OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LOWER(TRIM(psup.product_supplier_reference)), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''), CHAR(160), '') = '" . pSQL($qNoSp, true) . "'
                LIMIT 1500
            ";
            foreach (Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sqlExact) ?: [] as $r) {
                $candidate[] = (int)$r['id_product'];
            }

            $sqlPref = "
                SELECT DISTINCT p.id_product
                FROM `" . _DB_PREFIX_ . "product` p
                INNER JOIN `" . _DB_PREFIX_ . "product_shop` ps ON ps.id_product=p.id_product AND ps.id_shop=" . (int)$idShop . " AND ps.active=1
                LEFT JOIN `" . _DB_PREFIX_ . "product_supplier` psup ON psup.id_product=p.id_product AND psup.id_product_attribute=0
                WHERE LOWER(TRIM(p.reference)) LIKE '" . pSQL($qLower, true) . "%'
                   OR LOWER(TRIM(psup.product_supplier_reference)) LIKE '" . pSQL($qLower, true) . "%'
                LIMIT 4000
            ";
            foreach (Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sqlPref) ?: [] as $r) {
                $candidate[] = (int)$r['id_product'];
            }
        } catch (\Throwable $e) {}

        // 2) SPHINX search
        try {
            $clientPath = _PS_MODULE_DIR_ . 'sphinxsearch/src/Service/SphinxClient.php';
            if (file_exists($clientPath)) {
                require_once $clientPath;
                $host = Configuration::get('SPHINX_HOST') ?: '127.0.0.1';
                $port = (int)(Configuration::get('SPHINX_PORT') ?: 9306);
                $index = Configuration::get('SPHINX_INDEX') ?: 'products_index';
                $sphinx = new \SphinxSearch\Service\SphinxClient($host, $port, $index);

                $hits = $sphinx->search($expr, 8000) ?: [];
                $i = 0;
                foreach ($hits as $h) {
                    $pid = (int)($h['id'] ?? 0);
                    if ($pid <= 0) continue;
                    if (!isset($posMap[$pid])) $posMap[$pid] = $i++;
                    $candidate[] = $pid;
                }

                if (!empty($tokens)) {
                    $orQuery = implode(' | ', $tokens);
                    $hits2 = $sphinx->search($orQuery, 8000) ?: [];
                    foreach ($hits2 as $h) {
                        $pid = (int)($h['id'] ?? 0);
                        if ($pid <= 0) continue;
                        if (!isset($posMap[$pid])) $posMap[$pid] = $i++;
                        $candidate[] = $pid;
                    }
                }
            }
        } catch (\Throwable $e) {}

        // 3) NAME search in DB
        try {
            $sqlName = "
                SELECT DISTINCT p.id_product
                FROM `" . _DB_PREFIX_ . "product` p
                INNER JOIN `" . _DB_PREFIX_ . "product_shop` ps ON ps.id_product=p.id_product AND ps.id_shop=" . (int)$idShop . " AND ps.active=1
                INNER JOIN `" . _DB_PREFIX_ . "product_lang` pl ON pl.id_product=p.id_product AND pl.id_lang=" . (int)$idLang . " AND pl.id_shop=" . (int)$idShop . "
                WHERE LOWER(TRIM(pl.name)) LIKE '%" . pSQL($qLower, true) . "%'
                   OR LOWER(TRIM(pl.description_short)) LIKE '%" . pSQL($qLower, true) . "%'
                LIMIT 3000
            ";
            foreach (Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sqlName) ?: [] as $r) {
                $candidate[] = (int)$r['id_product'];
            }
        } catch (\Throwable $e) {}

        // Deduplicate
        $seen = [];
        $ids = [];
        foreach ($candidate as $pid) {
            $pid = (int)$pid;
            if ($pid <= 0 || isset($seen[$pid])) continue;
            $seen[$pid] = 1;
            $ids[] = $pid;
        }

        if (!$ids) {
            return ['ids' => [], 'meta' => [], 'debug' => []];
        }

        if (count($ids) > $limitIds) {
            $ids = array_slice($ids, 0, $limitIds);
        }

        // FETCH for SCORING
        $idList = implode(',', array_map('intval', $ids));
        $sql = "
            SELECT p.id_product, p.reference, pl.name, IFNULL(sa.quantity,0) AS quantity, psup.product_supplier_reference AS supplier_reference
            FROM `" . _DB_PREFIX_ . "product` p
            INNER JOIN `" . _DB_PREFIX_ . "product_shop` ps ON ps.id_product=p.id_product AND ps.id_shop=" . (int)$idShop . " AND ps.active=1
            INNER JOIN `" . _DB_PREFIX_ . "product_lang` pl ON pl.id_product=p.id_product AND pl.id_lang=" . (int)$idLang . " AND pl.id_shop=" . (int)$idShop . "
            LEFT JOIN `" . _DB_PREFIX_ . "stock_available` sa ON sa.id_product=p.id_product AND sa.id_product_attribute=0 AND sa.id_shop=" . (int)$idShop . "
            LEFT JOIN `" . _DB_PREFIX_ . "product_supplier` psup ON psup.id_product=p.id_product AND psup.id_product_attribute=0
            WHERE p.id_product IN (" . $idList . ")
        ";

        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql) ?: [];
        if (!$rows) return ['ids' => [], 'meta' => [], 'debug' => []];

        // SCORING
        foreach ($rows as &$r) {
            $ref = Tools::strtolower((string)$r['reference']);
            $sref = Tools::strtolower((string)$r['supplier_reference']);
            $name = Tools::strtolower((string)$r['name']);
            $prio = 0;

            if ($ref === $qLower || $sref === $qLower) $prio = 2000;
            elseif ($ref !== '' && strpos($ref, $qLower) === 0) $prio = 1400;
            elseif ($sref !== '' && strpos($sref, $qLower) === 0) $prio = 1400;
            elseif ($name !== '' && strpos($name, $qLower) === 0) $prio = 600;

            if (self::normNoSpace($ref) === $qNoSp) $prio += 9000;
            if (self::normNoSpace($sref) === $qNoSp) $prio += 9000;

            foreach ($longTokens as $t) {
                if ($ref !== '' && strpos($ref, $t) !== false) $prio += 120;
                if ($sref !== '' && strpos($sref, $t) !== false) $prio += 120;
                if ($name !== '' && strpos($name, $t) !== false) $prio += 100;
            }
            foreach ($shortTokens as $t) {
                if ($ref !== '' && strpos($ref, $t) !== false) $prio += 15;
                if ($sref !== '' && strpos($sref, $t) !== false) $prio += 15;
                if ($name !== '' && strpos($name, $t) !== false) $prio += 10;
            }

            $r['_prio'] = (int)$prio;
            $r['_pos'] = $posMap[(int)$r['id_product']] ?? 999999;
        }
        unset($r);

        usort($rows, function ($a, $b) {
            return [
                $b['_prio'],
                (int)$b['quantity'],
                (int)$a['_pos']
            ] <=> [
                $a['_prio'],
                (int)$a['quantity'],
                (int)$b['_pos']
            ];
        });

        $orderedIds = array_map(function ($r) { return (int)$r['id_product']; }, $rows);

        $meta = [];
        $debug = [];
        foreach ($rows as $r) {
            $pid = (int)$r['id_product'];
            $meta[$pid] = [
                'reference' => (string)$r['reference'],
                'supplier_reference' => (string)$r['supplier_reference'],
                'name' => (string)$r['name'],
            ];
            $debug[] = [
                'id' => $pid,
                'prio' => (int)$r['_prio'],
                'pos' => (int)$r['_pos'],
                'ref' => (string)$r['reference'],
                'sref' => (string)$r['supplier_reference'],
                'name' => (string)$r['name'],
                'qty' => (int)$r['quantity'],
            ];
        }

        return ['ids' => $orderedIds, 'meta' => $meta, 'debug' => $debug];
    }
}
