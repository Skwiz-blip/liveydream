-- Export des données privées de Supabase, pour la reprise dans MySQL (api/tools/import-supabase.php).
-- Supabase > SQL Editor : coller, exécuter, puis Export > Download CSV.
-- Enregistrer le fichier sous database/export-supabase.csv (jamais dans Git : il contient les mots de passe chiffrés).
-- Ne modifie rien dans Supabase.

select json_build_object(
  'version', 1,
  'exported_at', now(),
  'users', coalesce((select json_agg(json_build_object(
      'id', u.id, 'email', u.email, 'password_hash', u.encrypted_password,
      'email_confirmed_at', u.email_confirmed_at, 'last_sign_in_at', u.last_sign_in_at, 'created_at', u.created_at))
    from auth.users u), '[]'::json),
  'profiles', coalesce((select json_agg(p) from public.profiles p), '[]'::json),
  'site_content_private', coalesce((select json_agg(json_build_object('key', s.key, 'value', s.value, 'is_public', s.is_public, 'updated_at', s.updated_at))
    from public.site_content s where not s.is_public), '[]'::json),
  'articles', coalesce((select json_agg(json_build_object(
      'id', a.id, 'wp_id', a.wp_id, 'slug', a.slug, 'title', a.title, 'status', a.status, 'is_featured', a.is_featured,
      'allow_comments', a.allow_comments, 'author_id', a.author_id, 'author_name', a.author_name, 'reading_minutes', a.reading_minutes,
      'seo_title', a.seo_title, 'seo_description', a.seo_description, 'published_at', a.published_at, 'created_at', a.created_at, 'updated_at', a.updated_at))
    from public.articles a), '[]'::json),
  'comments', coalesce((select json_agg(json_build_object(
      'id', c.id, 'wp_id', c.wp_id, 'article_id', c.article_id, 'parent_id', c.parent_id, 'author_name', c.author_name, 'author_email', c.author_email,
      'author_user_id', c.author_user_id, 'content', c.content, 'status', c.status, 'previous_status', c.previous_status,
      'sender_ip', host(c.sender_ip), 'trashed_at', c.trashed_at, 'created_at', c.created_at, 'updated_at', c.updated_at))
    from public.comments c), '[]'::json),
  'contact_messages', coalesce((select json_agg(json_build_object(
      'id', m.id, 'name', m.name, 'company', m.company, 'email', m.email, 'whatsapp', m.whatsapp, 'need', m.need, 'budget', m.budget,
      'message', m.message, 'source', m.source, 'utm_source', m.utm_source, 'utm_medium', m.utm_medium, 'utm_campaign', m.utm_campaign,
      'referrer', m.referrer, 'status', m.status, 'sender_ip', host(m.sender_ip), 'created_at', m.created_at, 'updated_at', m.updated_at))
    from public.contact_messages m), '[]'::json),
  'job_applications', coalesce((select json_agg(json_build_object(
      'id', j.id, 'applied_for', j.applied_for, 'name', j.name, 'email', j.email, 'whatsapp', j.whatsapp, 'cv_url', j.cv_url,
      'message', j.message, 'source', j.source, 'utm_source', j.utm_source, 'utm_medium', j.utm_medium, 'utm_campaign', j.utm_campaign,
      'referrer', j.referrer, 'status', j.status, 'sender_ip', host(j.sender_ip), 'created_at', j.created_at, 'updated_at', j.updated_at))
    from public.job_applications j), '[]'::json)
)::text as export;
