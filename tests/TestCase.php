<?php

namespace Noop\Eupago\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use Noop\Eupago\EupagoServiceProvider;
use Noop\Eupago\Tests\Fixtures\TestPanelProvider;
use Noop\Eupago\Tests\Fixtures\User;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            EupagoServiceProvider::class,
            // Filament and what it needs, as a host app with a panel has them.
            LivewireServiceProvider::class,
            BladeCaptureDirectiveServiceProvider::class,
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
            TestPanelProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        if (self::usesPostgres() && self::env('EUPAGO_TEST_PGSQL_DATABASE') === '') {
            // Without a name libpq connects to the database named after the user, and its tables would be dropped.
            throw new RuntimeException('EUPAGO_TEST_DB=pgsql requires EUPAGO_TEST_PGSQL_DATABASE: the name of a dedicated, empty database.');
        }

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::usesPostgres() ? [
            'driver' => 'pgsql',
            'host' => self::env('EUPAGO_TEST_PGSQL_HOST', '127.0.0.1'),
            'port' => self::env('EUPAGO_TEST_PGSQL_PORT', '5432'),
            'database' => self::env('EUPAGO_TEST_PGSQL_DATABASE'),
            'username' => self::env('EUPAGO_TEST_PGSQL_USERNAME', 'postgres'),
            'password' => self::env('EUPAGO_TEST_PGSQL_PASSWORD'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ] : [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
    }

    /**
     * Whether the whole suite runs on PostgreSQL (EUPAGO_TEST_DB=pgsql) instead of in-memory SQLite.
     * Every table of EUPAGO_TEST_PGSQL_DATABASE is dropped before each test: point it at a
     * dedicated, empty database.
     */
    protected static function usesPostgres(): bool
    {
        return self::env('EUPAGO_TEST_DB') === 'pgsql';
    }

    /**
     * A variable of the test setup, read with getenv: the package has no .env.
     */
    private static function env(string $name, string $default = ''): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function defineDatabaseMigrations(): void
    {
        if (self::usesPostgres()) {
            // A clean schema: a failed test may leave tables behind.
            Schema::dropAllTables();
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
    }
}
