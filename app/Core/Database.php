<?php

namespace App\Core;

use Illuminate\Database\Capsule\Manager as Capsule;

class Database
{
    public static function initialize(): void
    {
        $capsule = new Capsule;

        $default = [
            'driver'    => $_ENV['DB_CONNECTION'] ?? '',
            'host'      => $_ENV['DB_HOST'] ?? '',
            'port'      => $_ENV['DB_PORT'] ?? null,
            'database'  => $_ENV['DB_DATABASE'] ?? '',
            'username'  => $_ENV['DB_USERNAME'] ?? '',
            'password'  => $_ENV['DB_PASSWORD'] ?? '',
            'charset'   => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix'    => '',
        ];
        $capsule->addConnection($default, 'default');

        // Hacer disponible Eloquent globalmente
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
    }
}
