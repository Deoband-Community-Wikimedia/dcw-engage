<?php
/**
 * DCW Engage - the goodies catalogue, stock and pictures.
 * Part of PointsModel, moved out unchanged (#391). It uses PointsModel's $pdo, constants and private helpers.
 */
require_once __DIR__ . '/GoodyImages.php';
trait PointsCatalogue
{
    // ---- Catalogue -----------------------------------------------------------------------------

    /** goodies.stock_json as [variant or STOCK_ALL => qty], or null when stock is not tracked. */
    public static function decodeStock($json): ?array
    {
        if ($json === null || $json === '' || $json === false) return null;
        $a = json_decode((string) $json, true);
        if (!is_array($a)) return null;
        return array_map(fn($n) => max(0, (int) $n), $a);
    }

    /** Items left for one variant ('' when the goody has no sizes). Null = stock is not tracked. */
    public static function stockFor(array $goody, string $variant = ''): ?int
    {
        $s = $goody['stock'] ?? null;
        if ($s === null) return null;
        $key = !empty($goody['variants']) ? $variant : self::STOCK_ALL;
        return (int) ($s[$key] ?? 0);
    }

    /** False only when stock is tracked and nothing is left in any size. */
    public static function inStock(array $goody): bool
    {
        $s = $goody['stock'] ?? null;
        return $s === null || array_sum($s) > 0;
    }

    /** Each goody comes with 'variants', 'stock' (null = not tracked), 'images' (the first is the cover) and 'max_per_order' (null = no limit). */
    public function goodies(bool $onlyActive = true): array
    {
        $sql = 'SELECT * FROM goodies' . ($onlyActive ? ' WHERE is_active = 1' : '') . ' ORDER BY points_cost, name';
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['variants'] = $r['variants_json'] ? (json_decode((string) $r['variants_json'], true) ?: []) : [];
            $r['stock'] = self::decodeStock($r['stock_json'] ?? null);
            $r['images'] = GoodyImages::decode($r['images_json'] ?? null);
            $r['max_per_order'] = ($r['max_per_order'] ?? null) === null ? null : max(1, (int) $r['max_per_order']);
        }
        unset($r);
        return $rows;
    }

    /**
     * Create ($id = null) or update a goody. $variantsCsv is "S, M, L".
     * $stock is null when stock is not tracked, otherwise [size => quantity] (or [STOCK_ALL => quantity] when
     * the goody has no sizes). Sizes missing from $stock count as 0.
     * $maxPerOrder is the most units one order may hold (1 to 99), or null for no limit.
     * Pictures are saved separately (setGoodyImages), so this never changes them.
     * @return array{ok:bool, error?:string, id?:int}
     */
    public function saveGoody(?int $id, string $name, string $description, int $cost, string $variantsCsv, bool $active, string $actorEmail, ?array $stock = null, ?int $maxPerOrder = null): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) return ['ok' => false, 'error' => 'Give the goody a name (up to 120 characters).'];
        if ($cost < 1 || $cost > 100000) return ['ok' => false, 'error' => 'The cost must be between 1 and 100000 points.'];
        $variants = array_values(array_unique(array_filter(array_map(fn($v) => mb_substr(trim($v), 0, 60), explode(',', $variantsCsv)), fn($v) => $v !== '')));
        $json = $variants ? json_encode($variants, JSON_UNESCAPED_UNICODE) : null;
        $desc = mb_substr(trim($description), 0, 500);
        $cap = $maxPerOrder === null ? null : max(1, min(99, $maxPerOrder));

        $stockJson = null;
        if ($stock !== null) {
            $clean = [];
            if ($variants) {
                foreach ($variants as $v) $clean[$v] = max(0, min(1000000, (int) ($stock[$v] ?? 0)));
            } else {
                $clean[self::STOCK_ALL] = max(0, min(1000000, (int) ($stock[self::STOCK_ALL] ?? 0)));
            }
            $stockJson = json_encode($clean, JSON_UNESCAPED_UNICODE);
        }

        try {
            if ($id) {
                $st = $this->pdo->prepare('UPDATE goodies SET name = :n, description = :d, points_cost = :c, variants_json = :v, stock_json = :k, max_per_order = :mx, is_active = :a WHERE id = :id');
                $st->execute([':n' => $name, ':d' => $desc, ':c' => $cost, ':v' => $json, ':k' => $stockJson, ':mx' => $cap, ':a' => $active ? 1 : 0, ':id' => $id]);
                $goodyId = $id;
            } else {
                $st = $this->pdo->prepare('INSERT INTO goodies (name, description, points_cost, variants_json, stock_json, max_per_order, is_active) VALUES (:n, :d, :c, :v, :k, :mx, :a)');
                $st->execute([':n' => $name, ':d' => $desc, ':c' => $cost, ':v' => $json, ':k' => $stockJson, ':mx' => $cap, ':a' => $active ? 1 : 0]);
                $goodyId = (int) $this->pdo->lastInsertId();
            }
        } catch (PDOException $e) {
            // goodies.name is unique (uniq_goody_name). Any other database error goes up to the page as usual.
            if (($e->errorInfo[1] ?? 0) === 1062) return ['ok' => false, 'error' => 'A goody with that name already exists.'];
            throw $e;
        }
        $this->audit($actorEmail, $id ? 'goodies.catalogue_edit' : 'goodies.catalogue_add', $name,
            $cost . ' pts, ' . ($active ? 'active' : 'inactive') . ', stock ' . ($stockJson ?? 'not tracked') . ', max per order ' . ($cap ?? 'none'));
        return ['ok' => true, 'id' => $goodyId];
    }

    /** The pictures saved for a goody, in display order (the first is the cover). */
    public function goodyImages(int $id): array
    {
        $st = $this->pdo->prepare('SELECT images_json FROM goodies WHERE id = :id');
        $st->execute([':id' => $id]);
        return GoodyImages::decode($st->fetchColumn());
    }

    /**
     * Replace a goody's picture list. The caller has already stored the new files (GoodyImages::process) and
     * deletes the dropped ones only after this succeeds.
     */
    public function setGoodyImages(int $id, array $images, string $actorEmail): void
    {
        $st = $this->pdo->prepare('UPDATE goodies SET images_json = :j WHERE id = :id');
        $st->execute([':j' => GoodyImages::encode($images), ':id' => $id]);
        $this->audit($actorEmail, 'goodies.catalogue_images', '#' . $id, count($images) . ' picture(s)');
    }
}
