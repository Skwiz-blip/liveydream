<?php
/* Lecture et écriture des tables : remplace l'API REST de Supabase (PostgREST), pour la petite partie
   qu'utilisent js/db.js, js/cms.js et l'admin :
     GET    /rest/v1/<table>?select=a,b,rel!inner(c)&col=eq.x&col=in.(…)&order=col.desc&limit=n
     POST   /rest/v1/<table>[?on_conflict=col]   (Prefer: return=representation, resolution=merge-duplicates)
     PATCH  /rest/v1/<table>?<filtres>
     DELETE /rest/v1/<table>?<filtres>
   Filtres : eq, neq, gt, gte, lt, lte, in, is (null, true, false). Droits : api/inc/tables.php. */
declare(strict_types=1);

const RESERVED_PARAMS = ['select', 'order', 'limit', 'offset', 'on_conflict', 'columns'];

/* La chaîne de requête lue telle quelle : PHP remplacerait les points des noms (articles.slug) */
function query_pairs(): array
{
    $out = [];
    foreach (explode('&', (string) ($_SERVER['QUERY_STRING'] ?? '')) as $part) {
        if ($part === '') continue;
        $i = strpos($part, '=');
        $k = urldecode($i === false ? $part : substr($part, 0, $i));
        $v = $i === false ? '' : urldecode(substr($part, $i + 1));
        $out[] = [$k, $v];
    }
    return $out;
}

function pairs_get(array $pairs, string $key): ?string
{
    foreach ($pairs as $p) if ($p[0] === $key) return $p[1];
    return null;
}

function bq(string $col): string
{
    return '`' . str_replace('`', '', $col) . '`';
}

function spec(string $table): array
{
    $s = table_specs();
    if (!isset($s[$table])) throw new ApiError(404, '42P01', 'Table inconnue : ' . $table);
    return $s[$table];
}

/* Règle d'accès d'une action ; null = refusé */
function rule(array $spec, string $action, ?array $u): array
{
    $r = ($spec[$action])($u);
    if ($r === null) {
        if ($u === null && $action === 'read') throw new ApiError(401, '42501', 'Connectez-vous pour voir ces informations.');
        deny();
    }
    return $r;
}

function rule_where(array $r, string $alias): array
{
    if (empty($r['where'])) return ['', []];
    return [str_replace('{t}', $alias, $r['where']), $r['params'] ?? []];
}

/* ---------- Valeurs ---------- */

function value_in(string $type, $v, string $col)
{
    if ($v === null) return null;
    switch ($type) {
        case 'bool':
            if (is_bool($v)) return $v ? 1 : 0;
            if ($v === 'true' || $v === 1 || $v === '1') return 1;
            if ($v === 'false' || $v === 0 || $v === '0') return 0;
            throw new ApiError(400, '22P02', "Valeur invalide pour $col.");
        case 'int':
            if (is_int($v) || (is_string($v) && preg_match('/^-?\d+$/', $v))) return (int) $v;
            if (is_float($v) && floor($v) == $v) return (int) $v;
            throw new ApiError(400, '22P02', "Nombre invalide pour $col.");
        case 'uuid':
            if (!is_uuid($v)) throw new ApiError(400, '22P02', "Identifiant invalide pour $col.");
            return strtolower($v);
        case 'json':
            return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        case 'time':
            return iso_in($v);
        default:
            if (is_array($v) || is_object($v)) throw new ApiError(400, '22P02', "Texte attendu pour $col.");
            if (is_bool($v)) return $v ? 'true' : 'false';
            return (string) $v;
    }
}

function value_out(string $type, $v)
{
    if ($v === null) return null;
    switch ($type) {
        case 'bool': return (int) $v === 1;
        case 'int': return (int) $v;
        case 'json': return json_decode((string) $v, false, 512, JSON_BIGINT_AS_STRING);
        case 'time': return iso_out((string) $v);
        default: return (string) $v;
    }
}

function row_out(array $spec, array $row, array $cols): array
{
    $o = [];
    foreach ($cols as $c) $o[$c] = value_out($spec['cols'][$c], $row[$c] ?? null);
    return $o;
}

/* ---------- select=… ---------- */

function split_top(string $s): array
{
    $out = [];
    $depth = 0;
    $cur = '';
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $ch = $s[$i];
        if ($ch === '(') $depth++;
        if ($ch === ')') $depth--;
        if ($ch === ',' && $depth === 0) { $out[] = trim($cur); $cur = ''; continue; }
        $cur .= $ch;
    }
    if (trim($cur) !== '') $out[] = trim($cur);
    return $out;
}

function parse_select(string $sel): array
{
    $cols = [];
    $embeds = [];
    foreach (split_top($sel === '' ? '*' : $sel) as $item) {
        if (preg_match('/^([a-z_]+)(!inner)?\((.*)\)$/', $item, $m)) {
            $embeds[$m[1]] = ['inner' => $m[2] !== '', 'cols' => split_top($m[3] === '' ? '*' : $m[3])];
        } elseif ($item === '*' || preg_match('/^[a-z_]+$/', $item)) {
            $cols[] = $item;
        } else {
            throw new ApiError(400, 'PGRST100', 'Sélection non prise en charge : ' . $item);
        }
    }
    return [$cols, $embeds];
}

function allowed_cols(array $spec, array $r): array
{
    return $r['cols'] ?? array_keys($spec['cols']);
}

function expand_cols(array $wanted, array $allowed, array $spec, string $table): array
{
    $out = [];
    foreach ($wanted as $c) {
        if ($c === '*') { foreach ($allowed as $a) $out[$a] = 1; continue; }
        if (!isset($spec['cols'][$c])) throw new ApiError(400, '42703', "Colonne inconnue : $table.$c");
        if (!in_array($c, $allowed, true)) deny();
        $out[$c] = 1;
    }
    return array_keys($out);
}

/* ---------- Filtres ---------- */

function parse_in_list(string $s): array
{
    if (!preg_match('/^\((.*)\)$/s', $s, $m)) throw new ApiError(400, 'PGRST100', 'Liste illisible.');
    $vals = [];
    $len = strlen($m[1]);
    $i = 0;
    while ($i < $len) {
        if ($m[1][$i] === '"') {
            $i++;
            $v = '';
            while ($i < $len) {
                $ch = $m[1][$i];
                if ($ch === '\\' && $i + 1 < $len) { $v .= $m[1][$i + 1]; $i += 2; continue; }
                if ($ch === '"' && $i + 1 < $len && $m[1][$i + 1] === '"') { $v .= '"'; $i += 2; continue; }
                if ($ch === '"') { $i++; break; }
                $v .= $ch;
                $i++;
            }
            $vals[] = $v;
            while ($i < $len && $m[1][$i] !== ',') $i++;
            $i++;
        } else {
            $j = strpos($m[1], ',', $i);
            if ($j === false) $j = $len;
            $vals[] = trim(substr($m[1], $i, $j - $i));
            $i = $j + 1;
        }
    }
    return $vals;
}

/* Condition SQL d'un filtre col=op.valeur */
function filter_sql(string $alias, string $col, string $type, string $expr, array &$params): string
{
    $neg = false;
    if (strpos($expr, 'not.') === 0) { $neg = true; $expr = substr($expr, 4); }
    $i = strpos($expr, '.');
    if ($i === false) throw new ApiError(400, 'PGRST100', "Filtre illisible : $col");
    $op = substr($expr, 0, $i);
    $val = substr($expr, $i + 1);
    $c = $alias . '.' . bq($col);
    $ops = ['eq' => '=', 'neq' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];
    if (isset($ops[$op])) {
        $params[] = value_in($type, $val, $col);
        $sql = "$c {$ops[$op]} ?";
    } elseif ($op === 'in') {
        $list = parse_in_list($val);
        if (!$list) $sql = '1 = 0';
        else {
            foreach ($list as $v) $params[] = value_in($type, $v, $col);
            $sql = "$c IN (" . implode(', ', array_fill(0, count($list), '?')) . ')';
        }
    } elseif ($op === 'is') {
        if ($val === 'null') $sql = "$c IS NULL";
        elseif ($val === 'true') $sql = "$c = 1";
        elseif ($val === 'false') $sql = "$c = 0";
        else throw new ApiError(400, 'PGRST100', "Filtre illisible : $col");
    } else {
        throw new ApiError(400, 'PGRST100', "Opérateur non pris en charge : $op");
    }
    return $neg ? "NOT ($sql)" : $sql;
}

/* Filtres de la requête sur la table (alias t) et ses tables liées (alias e_<nom>) */
function build_filters(string $table, array $spec, array $pairs, array &$params, array $embedSpecs = []): array
{
    $where = [];
    foreach ($pairs as [$k, $v]) {
        if (in_array($k, RESERVED_PARAMS, true)) continue;
        if (strpos($k, '.') !== false) {
            [$rel, $col] = explode('.', $k, 2);
            if (!isset($embedSpecs[$rel])) throw new ApiError(400, 'PGRST100', "Filtre sur une table non demandée : $rel");
            $es = $embedSpecs[$rel];
            if (!isset($es['cols'][$col])) throw new ApiError(400, '42703', "Colonne inconnue : $rel.$col");
            $where[] = filter_sql('e_' . $rel, $col, $es['cols'][$col], $v, $params);
            continue;
        }
        if (!isset($spec['cols'][$k])) throw new ApiError(400, '42703', "Colonne inconnue : $table.$k");
        $where[] = filter_sql('t', $k, $spec['cols'][$k], $v, $params);
    }
    return $where;
}

/* ---------- Lecture ---------- */

function rest_select(string $table, array $pairs, ?array $u): array
{
    $spec = spec($table);
    $r = rule($spec, 'read', $u);
    [$want, $embeds] = parse_select(pairs_get($pairs, 'select') ?? '*');
    $cols = expand_cols($want ?: [], allowed_cols($spec, $r), $spec, $table);
    $params = [];
    $joins = [];
    $embedSpecs = [];
    $embedCols = [];
    foreach ($embeds as $rel => $e) {
        if (!isset($spec['embed'][$rel])) throw new ApiError(400, 'PGRST200', "Pas de lien entre $table et $rel.");
        $es = spec($rel);
        $er = rule($es, 'read', $u);
        $ecols = expand_cols($e['cols'], allowed_cols($es, $er), $es, $rel);
        $alias = 'e_' . $rel;
        [$w, $wp] = rule_where($er, $alias);
        $on = "$alias." . bq($es['pk']) . ' = t.' . bq($spec['embed'][$rel]);
        if ($w !== '') { $on .= " AND ($w)"; $params = array_merge($params, $wp); }
        $joins[] = ($e['inner'] ? 'JOIN ' : 'LEFT JOIN ') . bq($rel) . " $alias ON $on";
        $embedSpecs[$rel] = $es;
        $embedCols[$rel] = $ecols;
    }
    $where = [];
    [$w, $wp] = rule_where($r, 't');
    if ($w !== '') { $where[] = "($w)"; }
    $whereParams = $wp;
    $fp = [];
    $where = array_merge($where, build_filters($table, $spec, $pairs, $fp, $embedSpecs));
    $params = array_merge($params, $whereParams, $fp);

    $sel = [];
    foreach ($cols as $c) $sel[] = 't.' . bq($c) . ' AS ' . bq($c);
    foreach ($embedCols as $rel => $ecols) {
        $sel[] = 'e_' . $rel . '.' . bq($embedSpecs[$rel]['pk']) . ' AS ' . bq("__{$rel}__pk");
        foreach ($ecols as $c) $sel[] = 'e_' . $rel . '.' . bq($c) . ' AS ' . bq("__{$rel}__$c");
    }
    if (!$sel) throw new ApiError(400, 'PGRST100', 'Aucune colonne demandée.');
    $sql = 'SELECT ' . implode(', ', $sel) . ' FROM ' . bq($table) . ' t ' . implode(' ', $joins);
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);

    $order = pairs_get($pairs, 'order');
    if ($order !== null && $order !== '') {
        $parts = [];
        foreach (explode(',', $order) as $o) {
            $bits = explode('.', trim($o));
            $c = $bits[0];
            if (!isset($spec['cols'][$c]) || !in_array($c, allowed_cols($spec, $r), true)) throw new ApiError(400, '42703', "Tri impossible : $c");
            $dir = in_array('desc', $bits, true) ? 'DESC' : 'ASC';
            $parts[] = 't.' . bq($c) . " $dir";
        }
        $sql .= ' ORDER BY ' . implode(', ', $parts);
    }
    $limit = pairs_get($pairs, 'limit');
    $offset = pairs_get($pairs, 'offset');
    if ($limit !== null) {
        if (!preg_match('/^\d{1,6}$/', $limit)) throw new ApiError(400, 'PGRST100', 'Limite invalide.');
        $sql .= ' LIMIT ' . (int) $limit;
        if ($offset !== null && preg_match('/^\d{1,9}$/', $offset)) $sql .= ' OFFSET ' . (int) $offset;
    }

    $rows = [];
    foreach (q($sql, $params)->fetchAll() as $row) {
        $o = row_out($spec, $row, $cols);
        foreach ($embedCols as $rel => $ecols) {
            if ($row["__{$rel}__pk"] === null) { $o[$rel] = null; continue; }
            $eo = [];
            foreach ($ecols as $c) $eo[$c] = value_out($embedSpecs[$rel]['cols'][$c], $row["__{$rel}__$c"]);
            $o[$rel] = $eo;
        }
        $rows[] = $o;
    }
    return $rows;
}

/* ---------- Écriture ---------- */

function prefer(): array
{
    $p = [];
    foreach (explode(',', header_value('Prefer')) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) === 2) $p[strtolower($kv[0])] = strtolower($kv[1]);
    }
    return $p;
}

function check_row_cols(array $row, array $allowed, array $spec, string $table): void
{
    foreach (array_keys($row) as $c) {
        if (!isset($spec['cols'][$c])) throw new ApiError(400, 'PGRST204', "Colonne inconnue : $table.$c");
        if (!in_array($c, $allowed, true)) deny();
    }
}

function typed(array $spec, array $row): array
{
    $o = [];
    foreach ($row as $c => $v) $o[$c] = value_in($spec['cols'][$c], $v, $c);
    return $o;
}

function db_insert(string $table, array $row): void
{
    $cols = array_keys($row);
    q('INSERT INTO ' . bq($table) . ' (' . implode(', ', array_map('bq', $cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($row));
}

function db_update(string $table, string $pk, $id, array $patch): void
{
    if (!$patch) return;
    $set = [];
    foreach (array_keys($patch) as $c) $set[] = bq($c) . ' = ?';
    q('UPDATE ' . bq($table) . ' SET ' . implode(', ', $set) . ' WHERE ' . bq($pk) . ' = ?', array_merge(array_values($patch), [$id]));
}

/* Lignes visées par une modification ou une suppression : filtres de la requête + droits */
function target_rows(string $table, array $spec, array $r, array $pairs): array
{
    $params = [];
    $where = build_filters($table, $spec, $pairs, $params);
    if (!$where) throw new ApiError(400, '21000', 'Modification sans filtre refusée.');
    [$w, $wp] = rule_where($r, 't');
    if ($w !== '') { $where[] = "($w)"; $params = array_merge($params, $wp); }
    return q('SELECT t.* FROM ' . bq($table) . ' t WHERE ' . implode(' AND ', $where) . ' FOR UPDATE', $params)->fetchAll();
}

/* Corps de la requête : les objets restent des objets ({} ne doit pas devenir []) */
function json_rows(): array
{
    $raw = file_get_contents('php://input', false, null, 0, MAX_JSON_BODY + 1);
    if ($raw === false || $raw === '') throw new ApiError(400, 'PGRST102', 'Aucune donnée envoyée.');
    if (strlen($raw) > MAX_JSON_BODY) throw new ApiError(413, 'too_large', 'Envoi trop volumineux.');
    $d = json_decode($raw, false, 512, JSON_BIGINT_AS_STRING);
    if (json_last_error() !== JSON_ERROR_NONE) throw new ApiError(400, 'PGRST102', 'Données JSON illisibles.');
    $list = is_array($d) ? $d : [$d];
    $rows = [];
    foreach ($list as $o) {
        if (!($o instanceof stdClass)) throw new ApiError(400, 'PGRST102', 'Ligne illisible.');
        $rows[] = get_object_vars($o);
    }
    return $rows;
}

function rest_insert(string $table, array $pairs, ?array $u): array
{
    $spec = spec($table);
    $rows = json_rows();
    $pref = prefer();
    $conflict = pairs_get($pairs, 'on_conflict');
    $merge = ($pref['resolution'] ?? '') === 'merge-duplicates';
    if ($conflict !== null && !in_array($conflict, $spec['unique'], true)) throw new ApiError(400, '42P10', "on_conflict invalide : $conflict");
    $ids = [];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new ApiError(400, 'PGRST102', 'Ligne illisible.');
        $existing = null;
        if ($conflict !== null && $merge && array_key_exists($conflict, $row)) {
            $existing = q('SELECT * FROM ' . bq($table) . ' WHERE ' . bq($conflict) . ' = ? FOR UPDATE', [value_in($spec['cols'][$conflict], $row[$conflict], $conflict)])->fetch() ?: null;
        }
        if ($existing) {
            // Mise à jour de la ligne existante, avec les droits de modification
            $r = rule($spec, 'update', $u);
            $patch = $row;
            unset($patch[$conflict], $patch[$spec['pk']]);
            check_row_cols($patch, $r['cols'] ?? [], $spec, $table);
            [$w, $wp] = rule_where($r, 't');
            if ($w !== '' && !q('SELECT 1 FROM ' . bq($table) . ' t WHERE t.' . bq($spec['pk']) . " = ? AND ($w)", array_merge([$existing[$spec['pk']]], $wp))->fetch()) deny();
            $patch = typed($spec, $patch);
            if (isset($spec['before_update'])) $patch = ($spec['before_update'])($existing, $patch, $u);
            db_update($table, $spec['pk'], $existing[$spec['pk']], $patch);
            $ids[] = $existing[$spec['pk']];
            continue;
        }
        $r = rule($spec, 'insert', $u);
        check_row_cols($row, $r['cols'] ?? [], $spec, $table);
        $row = typed($spec, $row);
        if ($spec['cols'][$spec['pk']] === 'uuid' && empty($row[$spec['pk']])) $row[$spec['pk']] = uuid4();
        // Colonnes TEXT : MySQL n'accepte pas de valeur par défaut, l'API la met
        foreach ($spec['defaults'] ?? [] as $c => $v) if (!array_key_exists($c, $row)) $row[$c] = $v;
        if (isset($spec['before_insert'])) $row = ($spec['before_insert'])($row, $u);
        db_insert($table, $row);
        $ids[] = $row[$spec['pk']];
    }
    if (($pref['return'] ?? 'minimal') !== 'representation') return [];
    $ids = array_values(array_unique(array_filter($ids, function ($v) { return $v !== null; })));
    if (!$ids) return [];
    // Comme Supabase : la ligne n'est renvoyée que si on a le droit de la lire
    $r = rule($spec, 'read', $u);
    $cols = allowed_cols($spec, $r);
    [$w, $wp] = rule_where($r, 't');
    $sql = 'SELECT t.* FROM ' . bq($table) . ' t WHERE t.' . bq($spec['pk']) . ' IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')' . ($w !== '' ? " AND ($w)" : '');
    return array_map(function ($row) use ($spec, $cols) { return row_out($spec, $row, $cols); }, q($sql, array_merge($ids, $wp))->fetchAll());
}

function rest_update(string $table, array $pairs, ?array $u): void
{
    $spec = spec($table);
    $r = rule($spec, 'update', $u);
    $rows = json_rows();
    $patch = count($rows) === 1 ? $rows[0] : [];
    if (!$patch) throw new ApiError(400, 'PGRST102', 'Aucune modification envoyée.');
    check_row_cols($patch, $r['cols'] ?? [], $spec, $table);
    $patch = typed($spec, $patch);
    foreach (target_rows($table, $spec, $r, $pairs) as $old) {
        $p = isset($spec['before_update']) ? ($spec['before_update'])($old, $patch, $u) : $patch;
        db_update($table, $spec['pk'], $old[$spec['pk']], $p);
    }
}

function rest_delete(string $table, array $pairs, ?array $u): void
{
    $spec = spec($table);
    $r = rule($spec, 'delete', $u);
    $ids = array_map(function ($row) use ($spec) { return $row[$spec['pk']]; }, target_rows($table, $spec, $r, $pairs));
    foreach (array_chunk($ids, 500) as $chunk) {
        q('DELETE FROM ' . bq($table) . ' WHERE ' . bq($spec['pk']) . ' IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk);
    }
}

/* Erreurs MySQL → mêmes codes que PostgreSQL, que js/db.js sait traduire */
function db_error(PDOException $e): ApiError
{
    $n = (int) ($e->errorInfo[1] ?? 0);
    switch ($n) {
        case 1062: return new ApiError(409, '23505', 'Cet élément existe déjà.');
        case 1451: return new ApiError(409, '23503', "Impossible : d'autres éléments en dépendent.");
        case 1452: return new ApiError(409, '23503', 'Élément lié introuvable.');
        case 4025: return new ApiError(400, '23514', 'Valeur refusée : vérifiez les champs (longueur, format de l\'email…).');
        case 1406: return new ApiError(400, '22001', 'Texte trop long.');
        case 1265: case 1366: return new ApiError(400, '22P02', 'Valeur invalide.');
        case 1048: return new ApiError(400, '23502', 'Champ obligatoire manquant.');
        case 1213: case 1205: return new ApiError(503, '40001', 'La base est occupée : réessayez.');
    }
    error_log('[LYD] erreur base : ' . $e->getMessage());
    return new ApiError(500, 'db_error', 'Erreur de la base de données.');
}

function rest_route(string $table, string $method, ?array $u): void
{
    if (!preg_match('/^[a-z_]+$/', $table)) throw new ApiError(404, '42P01', 'Table inconnue.');
    $pairs = query_pairs();
    if ($method === 'GET' || $method === 'HEAD') {
        header('Cache-Control: no-store');
        send_json(rest_select($table, $pairs, $u));
        return;
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($method === 'POST') {
            $out = rest_insert($table, $pairs, $u);
            $pdo->commit();
            if ((prefer()['return'] ?? 'minimal') === 'representation') send_json($out, 201);
            else send_json(null, 201);
            return;
        }
        if ($method === 'PATCH') { rest_update($table, $pairs, $u); $pdo->commit(); send_json(null, 204); return; }
        if ($method === 'DELETE') { rest_delete($table, $pairs, $u); $pdo->commit(); send_json(null, 204); return; }
        throw new ApiError(405, 'method', 'Méthode non prise en charge.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
