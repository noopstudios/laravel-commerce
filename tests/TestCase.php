<?php

namespace Noop\Commerce\Tests;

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
use Noop\Commerce\CommerceServiceProvider;
use Noop\Commerce\Tests\Fixtures\TestPanelProvider;
use Noop\Commerce\Tests\Fixtures\User;
use Noop\Eupago\EupagoServiceProvider;
use Noop\Moloni\MoloniServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LaravelSettingsServiceProvider::class,
            MoloniServiceProvider::class,
            EupagoServiceProvider::class,
            CommerceServiceProvider::class,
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
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::usesPostgres() ? [
            'driver' => 'pgsql',
            'host' => self::env('COMMERCE_TEST_PGSQL_HOST', '127.0.0.1'),
            'port' => self::env('COMMERCE_TEST_PGSQL_PORT', '5432'),
            'database' => self::env('COMMERCE_TEST_PGSQL_DATABASE'),
            'username' => self::env('COMMERCE_TEST_PGSQL_USERNAME', 'postgres'),
            'password' => self::env('COMMERCE_TEST_PGSQL_PASSWORD'),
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
     * Whether the whole suite runs on PostgreSQL (COMMERCE_TEST_DB=pgsql) instead of in-memory SQLite.
     * Every table of COMMERCE_TEST_PGSQL_DATABASE is dropped before each test: point it at a
     * dedicated, empty database.
     */
    protected static function usesPostgres(): bool
    {
        return self::env('COMMERCE_TEST_DB') === 'pgsql';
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
            // Without a database name libpq would connect to the user's database and drop its tables.
            if (self::env('COMMERCE_TEST_PGSQL_DATABASE') === '') {
                throw new RuntimeException('COMMERCE_TEST_DB=pgsql needs COMMERCE_TEST_PGSQL_DATABASE: a dedicated, empty database.');
            }

            // A clean schema: the settings table below is not rolled back, and a failed test may leave tables behind.
            Schema::dropAllTables();
        }

        // spatie/laravel-settings ships its migration as a stub, which loadMigrationsFrom() does not pick up.
        /** @var callable(): void $createSettingsTable */
        $createSettingsTable = [
            require __DIR__.'/../vendor/spatie/laravel-settings/database/migrations/create_settings_table.php.stub',
            'up',
        ];
        $createSettingsTable();

        $this->loadMigrationsFrom(['--path' => $this->migrationPaths(), '--realpath' => true]);
    }

    /**
     * Every migration path the providers registered (this package, Moloni, EuPago), plus the test users table.
     *
     * @return list<string>
     */
    protected function migrationPaths(): array
    {
        /** @var list<string> $paths */
        $paths = app('migrator')->paths();

        return [...$paths, __DIR__.'/database/migrations'];
    }
}
