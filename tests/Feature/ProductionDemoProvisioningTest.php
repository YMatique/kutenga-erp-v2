<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\Demo\DemoBillingSeeder;
use Database\Seeders\Demo\DemoCatalogSeeder;
use Database\Seeders\Demo\DemoCompanySeeder;
use Database\Seeders\Demo\DemoDataSeeder;
use Database\Seeders\Demo\DemoInventorySeeder;
use Database\Seeders\Demo\DemoPosSeeder;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductionDemoProvisioningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->detectEnvironment(fn () => 'production');
    }

    public function test_production_provisioning_is_disabled_by_default(): void
    {
        config(['demo.allow_production_seeding' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DEMO_DATA_PRODUCTION_ENABLED=true');

        $this->runSeeder(DemoDataSeeder::class);
    }

    public function test_individual_demo_seeders_cannot_bypass_the_production_guards(): void
    {
        config(['demo.allow_production_seeding' => true]);

        foreach ([
            DemoCompanySeeder::class,
            DemoCatalogSeeder::class,
            DemoInventorySeeder::class,
            DemoBillingSeeder::class,
            DemoPosSeeder::class,
        ] as $seeder) {
            try {
                $this->runSeeder($seeder);
                $this->fail("{$seeder} devia ser recusado em produção.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('DemoDataSeeder', $exception->getMessage());
            }
        }

        $this->assertSame(0, Company::count());
    }

    public function test_concurrent_production_provisioning_is_refused(): void
    {
        config(['demo.allow_production_seeding' => true]);
        $lock = Cache::lock('kutenga:demo-provisioning', 300);
        $this->assertTrue($lock->get());

        try {
            $this->runSeeder(DemoDataSeeder::class);
            $this->fail('Uma segunda execução concorrente devia ser recusada.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('outra execução em curso', $exception->getMessage());
        } finally {
            $lock->release();
        }

        $this->assertSame(0, Company::count());
    }

    public function test_it_refuses_a_database_with_an_existing_company_including_soft_deleted(): void
    {
        config(['demo.allow_production_seeding' => true]);
        Company::factory()->create()->delete();

        try {
            $this->runSeeder(DemoDataSeeder::class);
            $this->fail('O seeder devia recusar uma empresa existente.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('já existem empresas', $exception->getMessage());
        }

        $this->assertSame(1, Company::withTrashed()->count());
        $this->assertSame(0, Role::count());
    }

    public function test_it_refuses_a_database_with_an_existing_commercial_user(): void
    {
        config(['demo.allow_production_seeding' => true]);
        $user = User::factory()->withoutCompany()->create();

        try {
            $this->runSeeder(DemoDataSeeder::class);
            $this->fail('O seeder devia recusar um utilizador comercial existente.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('utilizadores comerciais', $exception->getMessage());
        }

        $this->assertSame([$user->id], User::pluck('id')->all());
        $this->assertSame(0, Company::count());
    }

    public function test_it_refuses_a_demo_email_collision_instead_of_modifying_a_super_admin(): void
    {
        config(['demo.allow_production_seeding' => true]);
        $superAdmin = User::factory()->withoutCompany()->create([
            'email' => DemoCompanySeeder::demoUserEmails()[0],
            'is_super_admin' => true,
        ])->fresh();
        $original = $superAdmin->getRawOriginal();

        try {
            $this->runSeeder(DemoDataSeeder::class);
            $this->fail('Uma colisão com o super-admin devia ser recusada.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('pertence a um super-administrador', $exception->getMessage());
        }

        $this->assertSame($original, $superAdmin->fresh()->getRawOriginal());
        $this->assertSame(0, Company::count());
    }

    public function test_it_uses_distinct_strong_passwords_prints_them_once_and_preserves_the_super_admin(): void
    {
        config(['demo.allow_production_seeding' => true]);
        $superAdmin = User::factory()->withoutCompany()->create([
            'name' => 'Super Admin existente',
            'email' => 'root@kutenga.test',
            'is_super_admin' => true,
            'status' => 'active',
        ]);
        $superAdmin->refresh();
        $originalSuperAdmin = $superAdmin->getRawOriginal();

        $this->assertSame(0, $this->runSeeder(DemoDataSeeder::class));
        $output = Artisan::output();
        $passwords = [];

        foreach (DemoCompanySeeder::demoUserEmails() as $email) {
            $this->assertSame(1, substr_count($output, $email), "{$email} devia ser mostrado exactamente uma vez.");
            $matched = preg_match('/'.preg_quote($email, '/').'\s+[|\x{2502}]\s+(\S+)\s+[|\x{2502}]/u', $output, $matches);
            $this->assertSame(1, $matched, "Não foi possível ler a password apresentada para {$email}.");

            $password = $matches[1];
            $passwords[] = $password;
            $this->assertSame(32, strlen($password));
            $this->assertMatchesRegularExpression('/[a-z]/', $password);
            $this->assertMatchesRegularExpression('/[A-Z]/', $password);
            $this->assertMatchesRegularExpression('/[0-9]/', $password);
            $this->assertMatchesRegularExpression('/[^a-zA-Z0-9]/', $password);
            $this->assertTrue(Hash::check($password, User::where('email', $email)->firstOrFail()->password));
        }

        $this->assertCount(count($passwords), array_unique($passwords));
        $this->assertSame($originalSuperAdmin, $superAdmin->fresh()->getRawOriginal());
    }

    public function test_a_failure_rolls_back_every_demo_write_and_does_not_print_credentials(): void
    {
        config(['demo.allow_production_seeding' => true]);

        try {
            $this->runSeeder(FailingDemoDataSeeder::class);
            $this->fail('O seeder de teste devia falhar.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Falha intencional depois dos seeders demo.', $exception->getMessage());
        }

        $this->assertSame(0, Company::withTrashed()->count());
        $this->assertSame(0, User::withTrashed()->count());
        $this->assertSame(0, Role::count());
        $this->assertStringNotContainsString('Guarde estas credenciais', Artisan::output());
    }

    public function test_super_admin_seeder_rejects_empty_and_invalid_emails(): void
    {
        foreach (['', 'sem-arroba', '@kutenga.test'] as $email) {
            config(['super-admin.email' => $email]);

            try {
                $this->runSeeder(SuperAdminSeeder::class);
                $this->fail("O email [{$email}] devia ser recusado.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('email válido', $exception->getMessage());
            }

            $this->assertSame(0, User::withTrashed()->count());
        }
    }

    /** @param class-string<Seeder> $class */
    private function runSeeder(string $class): int
    {
        return Artisan::call('db:seed', [
            '--class' => $class,
            '--force' => true,
            '--no-interaction' => true,
        ]);
    }
}

class FailingDemoDataSeeder extends DemoDataSeeder
{
    protected function seeders(): array
    {
        return [...parent::seeders(), AlwaysFailingSeeder::class];
    }
}

class AlwaysFailingSeeder extends Seeder
{
    public function run(): void
    {
        throw new RuntimeException('Falha intencional depois dos seeders demo.');
    }
}
