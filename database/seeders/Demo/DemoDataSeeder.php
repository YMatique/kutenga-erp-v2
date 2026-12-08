<?php

namespace Database\Seeders\Demo;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Dados de demonstração para apreciação e testes manuais.
 *
 * É idempotente: pode ser executado várias vezes sem duplicar registos.
 *
 *   php artisan db:seed --class="Database\Seeders\Demo\DemoDataSeeder"
 */
class DemoDataSeeder extends Seeder
{
    private const PROVISIONING_LOCK = 'kutenga:demo-provisioning';

    private static bool $productionProvisioningActive = false;

    private ?Lock $fallbackProvisioningLock = null;

    public function run(): void
    {
        $production = app()->isProduction();

        if ($production) {
            $this->guardProductionAuthorization();
            $this->acquireProductionLock();
        }

        try {
            if ($production) {
                $this->guardProductionDatabaseState();
            }

            $credentials = $production ? $this->generateCredentials() : $this->developmentCredentials();
            DemoCompanySeeder::usePasswords($credentials);
            self::$productionProvisioningActive = $production;

            try {
                DB::transaction(function (): void {
                    // Sem eventos: evita encher o registo de auditoria com criações dos dados demo.
                    Model::withoutEvents(fn () => $this->call($this->seeders()));
                });
            } finally {
                // As passwords em texto simples nunca sobrevivem ao processo de seed.
                DemoCompanySeeder::clearPasswords();
                self::$productionProvisioningActive = false;
            }

            $this->printCredentials($credentials);
        } finally {
            if ($production) {
                $this->releaseProductionLock();
            }
        }
    }

    /** @return array<int, class-string<Seeder>> */
    protected function seeders(): array
    {
        return [
            RoleAndPermissionSeeder::class,
            DemoCompanySeeder::class,
            DemoCatalogSeeder::class,
            DemoInventorySeeder::class,
            DemoBillingSeeder::class,
            DemoPosSeeder::class,
        ];
    }

    public static function assertAuthorizedChildSeeder(): void
    {
        if (app()->isProduction() && ! self::$productionProvisioningActive) {
            throw new RuntimeException(
                'Seeders demo individuais não podem correr em produção; execute DemoDataSeeder para aplicar as protecções.'
            );
        }
    }

    private function guardProductionAuthorization(): void
    {
        if (! config('demo.allow_production_seeding', false)) {
            throw new RuntimeException(
                'Provisionamento demo em produção recusado: defina DEMO_DATA_PRODUCTION_ENABLED=true explicitamente.'
            );
        }

        if (! $this->command) {
            throw new RuntimeException('Provisionamento demo em produção só pode ser executado num terminal.');
        }
    }

    private function guardProductionDatabaseState(): void
    {

        if (Company::withTrashed()->exists()) {
            throw new RuntimeException('Provisionamento demo recusado: já existem empresas cadastradas.');
        }

        if (User::withTrashed()
            ->where(fn ($query) => $query
                ->where('is_super_admin', false)
                ->orWhereNull('is_super_admin'))
            ->exists()) {
            throw new RuntimeException('Provisionamento demo recusado: já existem utilizadores comerciais cadastrados.');
        }

        $demoEmails = array_map('strtolower', DemoCompanySeeder::demoUserEmails());
        $superAdminEmails = User::withTrashed()
            ->where('is_super_admin', true)
            ->pluck('email')
            ->map(fn (string $email) => strtolower($email));

        if ($superAdminEmails->intersect($demoEmails)->isNotEmpty()) {
            throw new RuntimeException('Provisionamento demo recusado: um email demo pertence a um super-administrador.');
        }
    }

    private function acquireProductionLock(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $result = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::PROVISIONING_LOCK]);

            if ((int) ($result->acquired ?? 0) !== 1) {
                throw new RuntimeException('Provisionamento demo recusado: já existe outra execução em curso.');
            }

            return;
        }

        $this->fallbackProvisioningLock = Cache::lock(self::PROVISIONING_LOCK, 300);

        if (! $this->fallbackProvisioningLock->get()) {
            $this->fallbackProvisioningLock = null;

            throw new RuntimeException('Provisionamento demo recusado: já existe outra execução em curso.');
        }
    }

    private function releaseProductionLock(): void
    {
        try {
            if (DB::getDriverName() === 'mysql') {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::PROVISIONING_LOCK]);

                return;
            }

            $this->fallbackProvisioningLock?->release();
            $this->fallbackProvisioningLock = null;
        } catch (Throwable) {
            // O MySQL liberta o lock ao fechar a sessão; o fallback expira em 5 minutos.
            // A falha de limpeza não pode ocultar a excepção original do provisionamento.
        }
    }

    /** @return array<string, string> */
    private function generateCredentials(): array
    {
        $credentials = [];

        foreach (DemoCompanySeeder::demoUserEmails() as $email) {
            do {
                $password = Str::password(32);
            } while (in_array($password, $credentials, true));

            $credentials[$email] = $password;
        }

        return $credentials;
    }

    /** @return array<string, string> */
    private function developmentCredentials(): array
    {
        return array_fill_keys(DemoCompanySeeder::demoUserEmails(), DemoCompanySeeder::PASSWORD);
    }

    /** @param array<string, string> $credentials */
    private function printCredentials(array $credentials): void
    {
        if (! $this->command) {
            return;
        }

        $rows = [];
        foreach (DemoCompanySeeder::companies() as $data) {
            foreach ($data['users'] as $user) {
                $rows[] = [$data['company']['name'], $user['role'], $user['email'], $credentials[$user['email']]];
            }
        }

        $this->command->newLine();
        $this->command->info('Dados de demonstração criados. Guarde estas credenciais: não voltarão a ser mostradas.');
        $this->command->table(['Empresa', 'Papel', 'Email', 'Password'], $rows);
    }
}
