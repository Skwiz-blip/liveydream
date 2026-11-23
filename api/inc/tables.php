<?php
/* Tables accessibles par l'API et droits de chacun : remplace les règles RLS et les triggers de Supabase
   (database/schema.sql). Niveaux : visiteur (null), compte non activé ('none'), Éditeur ('staff'),
   Admin ('manager'), Super Admin ('super').
   read/insert/update/delete renvoient null (refusé : erreur 42501) ou les colonnes permises et une condition.
   Dans les conditions, {t} désigne la table. */
declare(strict_types=1);

const STAFF_KEYS = "('articles', 'campaigns', 'media')";

function deny(string $text = "Action refusée : votre compte n'a pas les droits nécessaires."): void
{
    throw new ApiError(403, '42501', $text);
}

/* Code 400 et non 429 : js/db.js remplacerait ce message par « Trop de tentatives » */
function too_many(): void
{
    throw new ApiError(400, 'P0001', "Trop d'envois depuis cette adresse, réessayez plus tard.");
}

function table_specs(): array
{
    static $s = null;
    if ($s !== null) return $s;

    $request_cols = ['name', 'email', 'whatsapp', 'message', 'source', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer'];
    $request_types = [
        'id' => 'uuid', 'name' => 'text', 'email' => 'text', 'whatsapp' => 'text',
        'message' => 'text', 'source' => 'text', 'utm_source' => 'text', 'utm_medium' => 'text', 'utm_campaign' => 'text', 'referrer' => 'text',
        'status' => 'text', 'sender_ip' => 'text', 'created_at' => 'time', 'updated_at' => 'time',
    ];
    /* Demandes des visiteurs : tout le monde envoie (5 par heure et par adresse IP), seuls Super Admin et Admin lisent */
    $requests = function (string $table, array $extraCols, array $extraTypes) use ($request_cols, $request_types) {
        return [
            'pk' => 'id',
            'unique' => ['id'],
            'defaults' => ['message' => ''],
            'cols' => array_merge($request_types, $extraTypes),
            'read' => function (?array $u) {
                if ($u === null) return null;
                return is_manager($u) ? [] : ['where' => '1 = 0'];
            },
            'insert' => function (?array $u) use ($request_cols, $extraCols) {
                return ['cols' => array_merge($request_cols, $extraCols)];
            },
            'before_insert' => function (array $row, ?array $u) use ($table) {
                if (!is_staff($u)) {
                    $row['sender_ip'] = client_ip();
                    if (!rate_ok($table . ':' . client_ip(), 5, 3600)) too_many();
                }
                if (array_key_exists('job_id', $row) && $row['job_id'] !== null) throw new ApiError(400, '23503', 'Offre inconnue.');
                return $row;
            },
            'update' => function (?array $u) { return is_manager($u) ? ['cols' => ['status']] : null; },
            'delete' => function (?array $u) { return is_manager($u) ? [] : null; },
        ];
    };

    $s = [
        'site_content' => [
            'pk' => 'key',
            'unique' => ['key'],
            'cols' => ['key' => 'text', 'value' => 'json', 'is_public' => 'bool', 'updated_by' => 'uuid', 'updated_at' => 'time'],
            'read' => function (?array $u) {
                if (is_manager($u)) return [];
                if (is_staff($u)) return ['where' => '({t}.is_public = 1 OR {t}.`key` IN ' . STAFF_KEYS . ')'];
                return ['where' => '{t}.is_public = 1'];
            },
            'insert' => function (?array $u) {
                if (is_manager($u) || is_staff($u)) return ['cols' => ['key', 'value', 'is_public']];
                return null;
            },
            'before_insert' => function (array $row, ?array $u) {
                if (!is_manager($u) && !in_array($row['key'] ?? '', ['articles', 'campaigns', 'media'], true)) deny();
                if (!preg_match('/^[a-zA-Z]+$/', (string) ($row['key'] ?? ''))) throw new ApiError(400, '23514', 'Nom de bloc invalide.');
                $row['updated_by'] = $u['id'];
                return $row;
            },
            'update' => function (?array $u) {
                if (is_manager($u)) return ['cols' => ['value', 'is_public']];
                if (is_staff($u)) return ['cols' => ['value', 'is_public'], 'where' => '{t}.`key` IN ' . STAFF_KEYS];
                return null;
            },
            'before_update' => function (array $old, array $patch, ?array $u) {
                $patch['updated_by'] = $u['id'];
                return $patch;
            },
            'delete' => function (?array $u) {
                if (is_manager($u)) return [];
                if (is_staff($u)) return ['where' => '{t}.`key` IN ' . STAFF_KEYS];
                return null;
            },
        ],

        'articles' => [
            'pk' => 'id',
            'unique' => ['id', 'slug', 'wp_id'],
            'defaults' => ['excerpt' => '', 'content_html' => '', 'seo_description' => ''],
            'cols' => [
                'id' => 'uuid', 'wp_id' => 'int', 'slug' => 'text', 'title' => 'text', 'excerpt' => 'text', 'content_html' => 'text', 'status' => 'text',
                'is_featured' => 'bool', 'allow_comments' => 'bool', 'author_id' => 'uuid', 'author_name' => 'text', 'reading_minutes' => 'int',
                'seo_title' => 'text', 'seo_description' => 'text', 'published_at' => 'time', 'created_at' => 'time', 'updated_at' => 'time',
            ],
            'read' => function (?array $u) {
                return is_staff($u) ? [] : ['where' => "{t}.status = 'published'"];
            },
            'insert' => function (?array $u) {
                return is_staff($u) ? ['cols' => ['id', 'wp_id', 'slug', 'title', 'excerpt', 'content_html', 'status', 'is_featured', 'allow_comments', 'author_id', 'author_name', 'reading_minutes', 'seo_title', 'seo_description', 'published_at']] : null;
            },
            'update' => function (?array $u) {
                return is_staff($u) ? ['cols' => ['wp_id', 'slug', 'title', 'excerpt', 'content_html', 'status', 'is_featured', 'allow_comments', 'author_id', 'author_name', 'reading_minutes', 'seo_title', 'seo_description', 'published_at']] : null;
            },
            'delete' => function (?array $u) { return is_staff($u) ? [] : null; },
        ],

        'comments' => [
            'pk' => 'id',
            'unique' => ['id', 'wp_id'],
            'cols' => [
                'id' => 'uuid', 'wp_id' => 'int', 'article_id' => 'uuid', 'parent_id' => 'uuid', 'author_name' => 'text', 'author_email' => 'text',
                'author_user_id' => 'uuid', 'content' => 'text', 'status' => 'text', 'previous_status' => 'text', 'sender_ip' => 'text',
                'trashed_at' => 'time', 'created_at' => 'time', 'updated_at' => 'time',
            ],
            'embed' => ['articles' => 'article_id'],
            /* Le visiteur lit les commentaires approuvés des articles publiés, sans email ni adresse IP */
            'read' => function (?array $u) {
                if (is_staff($u)) return [];
                $where = "{t}.status = 'approved' AND EXISTS (SELECT 1 FROM articles pa WHERE pa.id = {t}.article_id AND pa.status = 'published')";
                return ['cols' => ['id', 'article_id', 'parent_id', 'author_name', 'content', 'created_at'], 'where' => $u === null ? $where : '1 = 0'];
            },
            'insert' => function (?array $u) {
                if (is_staff($u)) return ['cols' => ['id', 'wp_id', 'article_id', 'parent_id', 'author_name', 'author_email', 'content', 'status', 'created_at']];
                if ($u === null) return ['cols' => ['article_id', 'parent_id', 'author_name', 'author_email', 'content']];
                return null;
            },
            'before_insert' => function (array $row, ?array $u) {
                $parent = null;
                if (!empty($row['parent_id'])) {
                    $parent = q('SELECT article_id, status FROM comments WHERE id = ?', [$row['parent_id']])->fetch();
                    if (!$parent || $parent['article_id'] !== ($row['article_id'] ?? null)) throw new ApiError(400, '23514', 'Cette réponse ne correspond pas à cet article.');
                }
                if (is_staff($u)) {
                    $row['author_user_id'] = $u['id'];
                    return $row;
                }
                if (!rate_ok('comments:' . client_ip(), 10, 3600)) too_many();
                $art = q('SELECT status, allow_comments FROM articles WHERE id = ?', [$row['article_id'] ?? ''])->fetch();
                if (!$art || $art['status'] !== 'published' || (int) $art['allow_comments'] !== 1) throw new ApiError(403, 'P0001', 'Les commentaires ne sont pas ouverts sur cet article.');
                $d = q("SELECT value FROM site_content WHERE `key` = 'discussion'")->fetchColumn();
                $d = $d ? json_decode((string) $d, true) : [];
                if (isset($d['enabled']) && $d['enabled'] === false) throw new ApiError(400, 'P0001', 'Les commentaires sont fermés.');
                if ($parent && $parent['status'] !== 'approved') throw new ApiError(400, '23514', 'Cette réponse ne correspond pas à un commentaire publié.');
                $row['status'] = (isset($d['moderate']) && $d['moderate'] === false) ? 'approved' : 'pending';
                $row['sender_ip'] = client_ip();
                $row['author_user_id'] = null;
                return $row;
            },
            'update' => function (?array $u) {
                return is_staff($u) ? ['cols' => ['author_name', 'author_email', 'content', 'status', 'created_at', 'parent_id']] : null;
            },
            'before_update' => function (array $old, array $patch, ?array $u) {
                if (array_key_exists('parent_id', $patch) && $patch['parent_id'] !== null) {
                    $p = q('SELECT article_id FROM comments WHERE id = ?', [$patch['parent_id']])->fetch();
                    if (!$p || $p['article_id'] !== $old['article_id'] || $patch['parent_id'] === $old['id']) throw new ApiError(400, '23514', 'Cette réponse ne correspond pas à cet article.');
                }
                if (array_key_exists('status', $patch) && $patch['status'] !== $old['status']) {
                    $patch['previous_status'] = $old['status'];
                    $patch['trashed_at'] = $patch['status'] === 'trash' ? now_db() : null;
                }
                return $patch;
            },
            'delete' => function (?array $u) { return is_staff($u) ? [] : null; },
        ],

        'contact_messages' => $requests('contact_messages', ['company', 'need', 'budget'], ['company' => 'text', 'need' => 'text', 'budget' => 'text']),
        'job_applications' => $requests('job_applications', ['job_id', 'applied_for', 'cv_url'], ['job_id' => 'uuid', 'applied_for' => 'text', 'cv_url' => 'text']),

        /* Comptes : chacun voit et modifie sa fiche ; l'équipe voit tout le monde ; seul un Super Admin change rôles et activations */
        'profiles' => [
            'pk' => 'id',
            'unique' => ['id', 'email'],
            'cols' => [
                'id' => 'uuid', 'email' => 'text', 'display_name' => 'text', 'role' => 'text', 'is_active' => 'bool', 'must_change_password' => 'bool',
                'last_sign_in_at' => 'time', 'created_at' => 'time', 'updated_at' => 'time',
            ],
            'read' => function (?array $u) {
                if ($u === null) return null;
                return is_staff($u) ? [] : ['where' => '{t}.id = ?', 'params' => [$u['id']]];
            },
            'insert' => function (?array $u) { return null; },
            'update' => function (?array $u) {
                if ($u === null) return null;
                $cols = ['display_name', 'role', 'is_active', 'must_change_password'];
                return is_super($u) ? ['cols' => $cols] : ['cols' => $cols, 'where' => '{t}.id = ?', 'params' => [$u['id']]];
            },
            'before_update' => function (array $old, array $patch, ?array $u) {
                $role = $patch['role'] ?? $old['role'];
                $active = array_key_exists('is_active', $patch) ? (int) $patch['is_active'] : (int) $old['is_active'];
                if (($role !== $old['role'] || $active !== (int) $old['is_active']) && !is_super($u)) {
                    deny('Seul un Super Admin peut changer un rôle ou activer un compte.');
                }
                if ($old['id'] === $u['id'] && $active === 0) throw new ApiError(400, 'P0001', 'Vous ne pouvez pas désactiver votre propre compte.');
                if ($old['role'] === 'super_admin' && (int) $old['is_active'] === 1 && ($role !== 'super_admin' || $active === 0)) {
                    $others = (int) q("SELECT COUNT(*) FROM profiles WHERE id <> ? AND role = 'super_admin' AND is_active = 1", [$old['id']])->fetchColumn();
                    if ($others === 0) throw new ApiError(400, 'P0001', 'Il doit rester au moins un Super Admin actif.');
                }
                if (array_key_exists('role', $patch) && !in_array($patch['role'], ['super_admin', 'admin', 'editor'], true)) throw new ApiError(400, '22P02', 'Rôle inconnu.');
                return $patch;
            },
            'delete' => function (?array $u) { return null; },
        ],
    ];
    return $s;
}
