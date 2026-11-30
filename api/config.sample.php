<?php
// Copie para config.php e ajuste. config.php NAO vai para o repositorio.
return [
    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'database' => 'minidot',
        'user'     => 'minidot',
        'password' => 'TROQUE_ESTA_SENHA',
    ],
    // Origens aceitas pelo painel e pelo /api/track.
    'allowed_origins' => ['https://minidot.me', 'https://www.minidot.me'],
    // Base publica do site, usada nos links de e-mail.
    'site_url' => 'https://minidot.me',
    // SMTP: deixe 'enabled' => false para operar sem e-mail. Nesse modo,
    // contas nascem ja confirmadas e o reset de senha e feito por um admin.
    'mail' => [
        'enabled' => false,
        'from'    => 'nao-responda@minidot.me',
        'host'    => '',
        'port'    => 587,
        'user'    => '',
        'password'=> '',
    ],
];
