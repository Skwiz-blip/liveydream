<?php
/* Modèle des réglages de l'API. Sur le serveur, la copie remplie s'appelle lyd-config.php et se trouve
   dans le dossier personnel, À CÔTÉ de public_html (jamais dedans, jamais dans Git) :
     ~/lyd-config.php
   Les valeurs de la base viennent de StackCP > Bases de données MySQL. */
return [
    // Base MySQL / MariaDB
    'db_host' => 'sdb-XX.hosting.stackcp.net',
    'db_name' => 'nom_de_la_base-123abc',
    'db_user' => 'nom_de_la_base-123abc',
    'db_pass' => 'mot de passe de la base',

    // Clé qui signe les connexions à l'admin : 64 caractères au hasard, à ne jamais partager.
    // Pour en fabriquer une : php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    'secret' => '',

    'site_url' => 'https://liveydream.com',
    'api_url' => 'https://liveydream.com/api',
    // Adresses autorisées à appeler l'API depuis le navigateur (en plus du site)
    'origins' => ['https://central.liveydream.com'],
    // Page de l'admin où mènent les liens reçus par email
    'admin_url' => 'https://central.liveydream.com/',

    // Images de la Médiathèque : dossier hors de public_html
    'media_dir' => '/home/sites/xxx/lyd-data/media',

    // Emails (confirmation de compte, mot de passe oublié)
    'mail_from' => 'contact@liveydream.com',
    'mail_name' => 'Live Y Dream',

    // Création de compte depuis la page de connexion de l'admin (le compte attend ensuite l'activation d'un Super Admin)
    'signup' => true,
];
