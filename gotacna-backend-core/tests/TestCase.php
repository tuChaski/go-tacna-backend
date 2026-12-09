<?php

namespace Tests;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // El contenedor publica PostgreSQL. RefreshDatabase ejecuta migrate:fresh:
        // forzar SQLite antes de crear Laravel impide borrar datos locales.
        foreach (['APP_ENV' => 'testing', 'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => ''] as $name => $value) {
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }

        parent::setUp();
    }

    protected function tokenPara(Usuario $usuario): string
    {
        return JWTAuth::fromUser($usuario);
    }

    /**
     * @return array<string, string>
     */
    protected function headersPara(Usuario $usuario): array
    {
        return [
            'Authorization' => 'Bearer '.$this->tokenPara($usuario),
            'Accept' => 'application/json',
        ];
    }
}
