<?php
namespace SphinxSearch\Service;

use PDO;
use PDOException;

class SphinxClient
{
    private PDO $pdo;

    // Индексы из sphinx.conf
    private const INDEX_PREFIX = 'products_prefix';
    private const INDEX_INFIX  = 'products_infix';

    // Веса полей: артикул сильнее имени
    private const FIELD_WEIGHTS = 'name=16,reference=32,brand=4,category=3';

    /**
     * @param string $host  – адрес SphinxQL (127.0.0.1)
     * @param int    $port  – порт SphinxQL (9306)
     * @param string $index – игнорируется (для совместимости)
     */
    public function __construct(string $host, int $port, string $index = '')
    {
        $dsn = "mysql:host={$host};port={$port};charset=utf8";
        try {
            $this->pdo = new PDO($dsn, '', '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT            => 2,
            ]);
        } catch (PDOException $e) {
            throw new PDOException('Sphinx connection failed: '.$e->getMessage());
        }
    }

    /** Экранирует спецсимволы Extended2 внутри одного токена. */
    private function escapeToken(string $word): string
    {
        return strtr($word, [
            '\\'=>'\\\\','|'=>'\\|','-'=>'\\-','!'=>'\\!','@'=>'\\@','~'=>'\\~','"'=>'\\"',
            '&'=>'\\&','/'=>'\\/','^'=>'\\^','$'=>'\\$','='=>'\\=','<'=>'\\<','>'=>'\\>',
            '('=>'\\(',')'=>'\\)','['=>'\\[',']'=>'\\]','\''=>"\\'"
        ]);
    }

    /** MATCH (префикс): начинается с... по всем целевым полям */
    private function buildPrefixMatch(string $q): string
    {
        $tokens = preg_split('~\s+~u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if (!$tokens) $tokens = [$q];

        $parts = [];
        foreach ($tokens as $t) {
            $t = mb_strtolower($t, 'UTF-8');
            if (mb_strlen($t, 'UTF-8') < 2) continue;
            $et = $this->escapeToken($t);
            $parts[] = "(@name ^{$et}* | @brand ^{$et}* | @category ^{$et}* | @reference ^{$et}*)";
        }
        if (!$parts) {
            $et = $this->escapeToken(mb_strtolower($q, 'UTF-8'));
            return "@(name,brand,category,reference) ^{$et}*";
        }
        // для многословных — OR между словами в первой фазе
        return implode(' | ', $parts);
    }

    /** MATCH (инфикс): вхождения внутри + префикс по reference */
    private function buildInfixMatch(string $q): string
    {
        $tokens = preg_split('~\s+~u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if (!$tokens) $tokens = [$q];

        $clauses = [];
        foreach ($tokens as $t) {
            $t = mb_strtolower($t, 'UTF-8');
            if (mb_strlen($t, 'UTF-8') < 2) continue;
            $et = $this->escapeToken($t);
            $clauses[] = "(@(name,brand,category) *{$et}* | @reference {$et}*)";
        }
        if (!$clauses) {
            $et = $this->escapeToken(mb_strtolower($q, 'UTF-8'));
            return "@(name,brand,category) *{$et}* | @reference {$et}*";
        }
        // AND повышает точность на многословных запросах
        return implode(' & ', $clauses);
    }

    /**
     * Поиск в 3 шага:
     *  0) Жёсткий приоритет артикула (точное совпадение + префикс)
     *  1) Префиксные попадания (prefix-индекс)
     *  2) Инфиксные попадания (infix-индекс)
     * Возвращает массив ['id'=>INT, 'relevance'=>INT]
     */
    public function search(string $query, int $limit = 20): array
    {
        $query = trim($query);
        if ($query === '' || mb_strlen($query, 'UTF-8') < 1) return [];

        $limit   = max(1, (int)$limit);
        $results = [];
        $usedIds = [];

        // === 0) Артикул — точное совпадение и префикс
        $qeq = mb_strtolower($query, 'UTF-8');
        $qEsc = $this->escapeToken($qeq);
        $m0 = '(@reference "'.$qEsc.'" | @reference '.$qEsc.'*)';
        $sql0 = "
            SELECT id, WEIGHT() AS relevance, IF(reference_attr=:qeq,1,0) AS exact_ref
            FROM ".self::INDEX_INFIX."
            WHERE MATCH(:m)
            ORDER BY exact_ref DESC, relevance DESC
            LIMIT :lim
            OPTION field_weights=(".self::FIELD_WEIGHTS.")
        ";
        try {
            $st0 = $this->pdo->prepare($sql0);
            $st0->bindValue(':m',   $m0,   PDO::PARAM_STR);
            $st0->bindValue(':qeq', $qeq,  PDO::PARAM_STR);
            $st0->bindValue(':lim', $limit, PDO::PARAM_INT);
            $st0->execute();
            $phase0 = $st0->fetchAll() ?: [];
        } catch (\Throwable $e) {
            $phase0 = [];
        }
        foreach ($phase0 as $r) {
            $id = (int)$r['id'];
            if (!isset($usedIds[$id])) {
                $results[] = $r;
                $usedIds[$id] = true;
                if (count($results) >= $limit) return $results;
            }
        }

        // === 1) Префиксы (products_prefix)
        $m1 = $this->buildPrefixMatch($query);
        $sql1 = "
            SELECT id, WEIGHT() AS relevance, IF(reference_attr=:qeq,1,0) AS exact_ref
            FROM ".self::INDEX_PREFIX."
            WHERE MATCH(:m)
            ORDER BY exact_ref DESC, relevance DESC
            LIMIT :lim
            OPTION field_weights=(".self::FIELD_WEIGHTS.")
        ";
        try {
            $st1 = $this->pdo->prepare($sql1);
            $st1->bindValue(':m',   $m1,   PDO::PARAM_STR);
            $st1->bindValue(':qeq', $qeq,  PDO::PARAM_STR);
            $st1->bindValue(':lim', $limit, PDO::PARAM_INT);
            $st1->execute();
            $phase1 = $st1->fetchAll() ?: [];
        } catch (PDOException $e) {
            $phase1 = [];
        }
        foreach ($phase1 as $r) {
            $id = (int)$r['id'];
            if (!isset($usedIds[$id])) {
                $results[] = $r;
                $usedIds[$id] = true;
                if (count($results) >= $limit) return $results;
            }
        }

        // === 2) Инфиксы (products_infix), исключая уже найденные
        $need = $limit - count($results);
        if ($need > 0) {
            $m2    = $this->buildInfixMatch($query);
            $notIn = $usedIds ? ' AND id NOT IN ('.implode(',', array_keys($usedIds)).')' : '';
            $sql2 = "
                SELECT id, WEIGHT() AS relevance, IF(reference_attr=:qeq,1,0) AS exact_ref
                FROM ".self::INDEX_INFIX."
                WHERE MATCH(:m) {$notIn}
                ORDER BY exact_ref DESC, relevance DESC
                LIMIT :lim
                OPTION field_weights=(".self::FIELD_WEIGHTS.")
            ";
            try {
                $st2 = $this->pdo->prepare($sql2);
                $st2->bindValue(':m',   $m2,   PDO::PARAM_STR);
                $st2->bindValue(':qeq', $qeq,  PDO::PARAM_STR);
                $st2->bindValue(':lim', $need, PDO::PARAM_INT);
                $st2->execute();
                $phase2 = $st2->fetchAll() ?: [];
            } catch (PDOException $e) {
                $phase2 = [];
            }
            foreach ($phase2 as $r) {
                $id = (int)$r['id'];
                if (!isset($usedIds[$id])) {
                    $results[] = $r;
                    $usedIds[$id] = true;
                    if (count($results) >= $limit) break;
                }
            }
        }

        return $results;
    }
}
