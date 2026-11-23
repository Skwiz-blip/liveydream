-- =============================================================================
-- Live Y Dream - base MySQL / MariaDB (hébergement Afrique.host)
-- Remplace la base PostgreSQL de Supabase. Reprend seulement les tables utilisées
-- par le site et l'admin ; les droits (qui lit, qui écrit) sont appliqués par
-- l'API PHP (api/inc/tables.php), qui remplace les règles RLS de Supabase.
--
-- À exécuter une seule fois sur une base vide : phpMyAdmin > Importer, ou
--   mysql -h <serveur> -u <utilisateur> -p <base> < database/mysql/schema.sql
-- =============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
-- Compatible MariaDB et MySQL 8 : pas de valeur par défaut sur les colonnes TEXT (l'API les remplit),
-- pas de règle CHECK sur une colonne liée par clé étrangère.

CREATE TABLE auth_users (
  id CHAR(36) NOT NULL,
  email VARCHAR(254) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  email_confirmed_at DATETIME(6) NULL,
  confirm_token_hash CHAR(64) NULL,
  confirm_sent_at DATETIME(6) NULL,
  recovery_token_hash CHAR(64) NULL,
  recovery_sent_at DATETIME(6) NULL,
  last_sign_in_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY auth_users_email (email),
  KEY auth_users_confirm (confirm_token_hash),
  KEY auth_users_recovery (recovery_token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_sessions (
  id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  refresh_hash CHAR(64) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  refreshed_at DATETIME(6) NULL,
  expires_at DATETIME(6) NOT NULL,
  revoked_at DATETIME(6) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY auth_sessions_refresh (refresh_hash),
  KEY auth_sessions_user (user_id),
  CONSTRAINT auth_sessions_user FOREIGN KEY (user_id) REFERENCES auth_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  bucket VARCHAR(190) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY rate_limits_bucket (bucket, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE profiles (
  id CHAR(36) NOT NULL,
  email VARCHAR(254) NOT NULL,
  display_name VARCHAR(120) NOT NULL,
  role ENUM('super_admin', 'admin', 'editor') NOT NULL DEFAULT 'editor',
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  last_sign_in_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY profiles_email (email),
  CONSTRAINT profiles_user FOREIGN KEY (id) REFERENCES auth_users (id) ON DELETE CASCADE,
  CONSTRAINT profiles_name CHECK (CHAR_LENGTH(display_name) BETWEEN 1 AND 120)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE articles (
  id CHAR(36) NOT NULL,
  wp_id BIGINT NULL,
  slug VARCHAR(200) NOT NULL,
  title VARCHAR(300) NOT NULL,
  excerpt TEXT NOT NULL,
  content_html MEDIUMTEXT NOT NULL,
  status ENUM('draft', 'published') NOT NULL DEFAULT 'draft',
  is_featured TINYINT(1) NOT NULL DEFAULT 0,
  allow_comments TINYINT(1) NOT NULL DEFAULT 1,
  author_id CHAR(36) NULL,
  author_name VARCHAR(255) NOT NULL DEFAULT '',
  reading_minutes INT NOT NULL DEFAULT 1,
  seo_title VARCHAR(500) NOT NULL DEFAULT '',
  seo_description TEXT NOT NULL,
  published_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY articles_slug (slug),
  UNIQUE KEY articles_wp (wp_id),
  KEY articles_public_list (status, published_at),
  KEY articles_author (author_id),
  CONSTRAINT articles_author FOREIGN KEY (author_id) REFERENCES profiles (id) ON DELETE SET NULL,
  CONSTRAINT articles_slug_format CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$'),
  CONSTRAINT articles_title CHECK (CHAR_LENGTH(title) BETWEEN 1 AND 300),
  CONSTRAINT articles_minutes CHECK (reading_minutes > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE comments (
  id CHAR(36) NOT NULL,
  wp_id BIGINT NULL,
  article_id CHAR(36) NOT NULL,
  parent_id CHAR(36) NULL,
  author_name VARCHAR(120) NOT NULL,
  author_email VARCHAR(254) NOT NULL,
  author_user_id CHAR(36) NULL,
  content TEXT NOT NULL,
  status ENUM('pending', 'approved', 'spam', 'trash') NOT NULL DEFAULT 'pending',
  previous_status ENUM('pending', 'approved', 'spam', 'trash') NULL,
  sender_ip VARCHAR(45) NULL,
  trashed_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY comments_wp (wp_id),
  KEY comments_inbox (status, created_at),
  KEY comments_article (article_id, status),
  KEY comments_parent (parent_id),
  KEY comments_ip_recent (sender_ip, created_at),
  KEY comments_author_user (author_user_id),
  CONSTRAINT comments_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
  CONSTRAINT comments_parent FOREIGN KEY (parent_id) REFERENCES comments (id) ON DELETE SET NULL,
  CONSTRAINT comments_author_user FOREIGN KEY (author_user_id) REFERENCES profiles (id) ON DELETE SET NULL,
  CONSTRAINT comments_author_name CHECK (CHAR_LENGTH(author_name) BETWEEN 1 AND 120),
  CONSTRAINT comments_email CHECK (author_email REGEXP '^[^@[:space:]]+@[^@[:space:]]+\\.[^@[:space:]]+$'),
  CONSTRAINT comments_content CHECK (CHAR_LENGTH(content) BETWEEN 1 AND 5000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE contact_messages (
  id CHAR(36) NOT NULL,
  name VARCHAR(120) NOT NULL,
  company VARCHAR(200) NOT NULL DEFAULT '',
  email VARCHAR(254) NOT NULL,
  whatsapp VARCHAR(40) NOT NULL,
  need VARCHAR(200) NOT NULL DEFAULT '',
  budget VARCHAR(100) NOT NULL DEFAULT '',
  message TEXT NOT NULL,
  source VARCHAR(60) NOT NULL DEFAULT '',
  utm_source VARCHAR(200) NOT NULL DEFAULT '',
  utm_medium VARCHAR(200) NOT NULL DEFAULT '',
  utm_campaign VARCHAR(200) NOT NULL DEFAULT '',
  referrer VARCHAR(200) NOT NULL DEFAULT '',
  status ENUM('new', 'read', 'archived') NOT NULL DEFAULT 'new',
  sender_ip VARCHAR(45) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY contact_messages_inbox (status, created_at),
  KEY contact_messages_ip_recent (sender_ip, created_at),
  CONSTRAINT contact_messages_name CHECK (CHAR_LENGTH(name) BETWEEN 1 AND 120),
  CONSTRAINT contact_messages_email CHECK (email REGEXP '^[^@[:space:]]+@[^@[:space:]]+\\.[^@[:space:]]+$'),
  CONSTRAINT contact_messages_whatsapp CHECK (CHAR_LENGTH(whatsapp) BETWEEN 1 AND 40),
  CONSTRAINT contact_messages_message CHECK (CHAR_LENGTH(message) <= 5000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_applications (
  id CHAR(36) NOT NULL,
  job_id CHAR(36) NULL,
  applied_for VARCHAR(200) NOT NULL,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(254) NOT NULL,
  whatsapp VARCHAR(40) NOT NULL,
  cv_url VARCHAR(500) NULL,
  message TEXT NOT NULL,
  source VARCHAR(60) NOT NULL DEFAULT '',
  utm_source VARCHAR(200) NOT NULL DEFAULT '',
  utm_medium VARCHAR(200) NOT NULL DEFAULT '',
  utm_campaign VARCHAR(200) NOT NULL DEFAULT '',
  referrer VARCHAR(200) NOT NULL DEFAULT '',
  status ENUM('new', 'read', 'archived') NOT NULL DEFAULT 'new',
  sender_ip VARCHAR(45) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY job_applications_inbox (status, created_at),
  KEY job_applications_ip_recent (sender_ip, created_at),
  CONSTRAINT job_applications_applied_for CHECK (CHAR_LENGTH(applied_for) BETWEEN 1 AND 200),
  CONSTRAINT job_applications_name CHECK (CHAR_LENGTH(name) BETWEEN 1 AND 120),
  CONSTRAINT job_applications_email CHECK (email REGEXP '^[^@[:space:]]+@[^@[:space:]]+\\.[^@[:space:]]+$'),
  CONSTRAINT job_applications_whatsapp CHECK (CHAR_LENGTH(whatsapp) BETWEEN 1 AND 40),
  CONSTRAINT job_applications_cv CHECK (cv_url IS NULL OR cv_url REGEXP '^[Hh][Tt][Tt][Pp][Ss]?://'),
  CONSTRAINT job_applications_message CHECK (CHAR_LENGTH(message) <= 5000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE site_content (
  `key` VARCHAR(64) NOT NULL,
  value LONGTEXT NOT NULL,
  is_public TINYINT(1) NOT NULL DEFAULT 1,
  updated_by CHAR(36) NULL,
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`key`),
  KEY site_content_updated_by (updated_by),
  CONSTRAINT site_content_updated_by FOREIGN KEY (updated_by) REFERENCES profiles (id) ON DELETE SET NULL,
  CONSTRAINT site_content_key CHECK (`key` REGEXP '^[a-zA-Z]+$'),
  CONSTRAINT site_content_json CHECK (JSON_VALID(value))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO site_content (`key`, value, is_public) VALUES ('discussion', '{"enabled": true, "moderate": true}', 0);
