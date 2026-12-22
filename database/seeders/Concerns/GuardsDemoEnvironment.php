<?php

namespace Database\Seeders\Concerns;

use RuntimeException;

trait GuardsDemoEnvironment
{
    protected function assertDemoEnvironment(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Демонстрационные данные разрешено создавать только в окружении local или testing.');
        }
    }

    protected function demoPassword(): string
    {
        $password = env('DEMO_PASSWORD');
        if (! is_string($password) || trim($password) === '') {
            throw new RuntimeException('Укажите непустой DEMO_PASSWORD в локальном .env перед созданием демонстрационных аккаунтов.');
        }

        return $password;
    }
}
