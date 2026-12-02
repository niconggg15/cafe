<?php

namespace Tests\Feature;

use App\Models\Bahan;
use App\Models\Menu;
use App\Models\Pesanan;
use App\Models\Resep;
use App\Models\User;
use App\Services\PesananService;
use App\Services\SupplierService;
use Database\Seeders\DemoSeeder;
use Database\Seeders\KategoriMenuSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WebWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('bahan', function (Blueprint $table) {
            $table->id();
            $table->string('nama_bahan');
            $table->string('satuan');
            $table->decimal('stok', 12, 3)->default(0);
            $table->decimal('batas_minimum', 12, 3)->default(0);
            $table->decimal('harga_per_satuan', 12, 2)->default(0);
            $table->dateTime('harga_diperbarui_at')->nullable();
            $table->timestamps();
        });
        Schema::create('menu', function (Blueprint $table) {
            $table->id();
            $table->string('nama_menu');
            $table->string('kategori')->default('Minuman');
            $table->decimal('harga_jual', 12, 2);
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('kategori_menu', function (Blueprint $table) {
            $table->id();
            $table->string('kode_kategori')->unique();
            $table->string('nama_kategori')->unique();
            $table->timestamps();
        });
        Schema::create('resep', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('menu_id');
            $table->unsignedBigInteger('bahan_id');
            $table->decimal('takaran', 12, 3);
            $table->timestamps();
        });
        Schema::create('pesanan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kasir_id')->nullable();
            $table->unsignedTinyInteger('no_meja');
            $table->string('metode_bayar');
            $table->string('status');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('service_charge', 12, 2);
            $table->decimal('pajak', 12, 2);
            $table->decimal('total_bayar', 12, 2);
            $table->timestamps();
        });
        Schema::create('detail_pesanan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pesanan_id');
            $table->unsignedBigInteger('menu_id');
            $table->unsignedInteger('jumlah');
            $table->decimal('harga_saat_transaksi', 12, 2);
            $table->string('nama_menu');
            $table->json('resep_saat_transaksi')->nullable();
            $table->timestamps();
        });
        Schema::create('stok_masuk', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bahan_id');
            $table->unsignedBigInteger('user_id');
            $table->date('tanggal');
            $table->decimal('jumlah', 12, 3);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('username')->nullable()->unique();
            $table->string('no_hp')->nullable()->unique();
            $table->string('email')->nullable();
            $table->string('password');
            $table->string('role');
            $table->boolean('wajib_ganti_password')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function test_order_deducts_stock_and_cancellation_restores_current_recipe(): void
    {
        $bahan = Bahan::create([
            'nama_bahan' => 'Biji kopi',
            'satuan' => 'g',
            'stok' => 500,
            'harga_per_satuan' => 100,
        ]);
        $menu = Menu::create(['nama_menu' => 'Kopi Senja', 'harga_jual' => 20000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);

        $service = app(PesananService::class);
        $pesanan = $service->buat([
            'items' => [$menu->id => 2],
            'no_meja' => 3,
            'metode_bayar' => 'Tunai',
        ], 9);

        $this->assertSame(480.0, (float) $bahan->fresh()->stok);
        $this->assertSame(2000.0, (float) $pesanan->service_charge);
        $this->assertSame(4200.0, (float) $pesanan->pajak);
        $this->assertSame(46200.0, (float) $pesanan->total_bayar);
        $service->batalkan($pesanan);

        $this->assertSame(500.0, (float) $bahan->fresh()->stok);
        $this->assertSame('Dibatalkan', $pesanan->fresh()->status);
    }

    public function test_csv_import_converts_units_matches_recipe_typo_and_is_idempotent(): void
    {
        $this->seed(KategoriMenuSeeder::class);
        $this->artisan('impor:data-awal')->assertExitCode(0);

        $this->assertSame(20, Bahan::count());
        $this->assertSame(14, Menu::count());
        $this->assertSame(63, Resep::count());
        $this->assertSame('Minuman', Menu::where('nama_menu', 'Espresso')->value('kategori'));
        $this->assertSame(5000.0, (float) Bahan::where('nama_bahan', 'Biji kopi arabika')->value('stok'));
        $this->assertSame(180.0, (float) Bahan::where('nama_bahan', 'Biji kopi arabika')->value('harga_per_satuan'));

        $flatWhite = Menu::where('nama_menu', 'Flat White')->firstOrFail();
        $arabika = Bahan::where('nama_bahan', 'Biji kopi arabika')->firstOrFail();
        $this->assertSame(18.0, (float) Resep::where('menu_id', $flatWhite->id)->where('bahan_id', $arabika->id)->value('takaran'));
        $this->assertSame(4, Resep::where('menu_id', Menu::where('nama_menu', 'Latte')->value('id'))->count());
        $this->assertSame(6, Resep::where('menu_id', Menu::where('nama_menu', 'Mocha')->value('id'))->count());

        $this->seed(DemoSeeder::class);
        $this->assertSame(300.0, (float) Bahan::where('nama_bahan', 'Susu UHT')->value('stok'));

        $this->artisan('impor:data-awal')->assertExitCode(0);
        $this->assertSame(20, Bahan::count());
        $this->assertSame(14, Menu::count());
        $this->assertSame(63, Resep::count());
    }

    public function test_cancellation_restores_stock_using_the_transaction_recipe_snapshot(): void
    {
        $bahan = Bahan::create([
            'nama_bahan' => 'Biji kopi',
            'satuan' => 'g',
            'stok' => 500,
            'harga_per_satuan' => 100,
        ]);
        $menu = Menu::create(['nama_menu' => 'Kopi Senja', 'harga_jual' => 20000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);

        $service = app(PesananService::class);
        $pesanan = $service->buat([
            'items' => [$menu->id => 2],
            'no_meja' => 3,
            'metode_bayar' => 'Tunai',
        ], 9);

        Resep::where('menu_id', $menu->id)->update(['takaran' => 20]);
        $service->batalkan($pesanan);

        $this->assertSame(500.0, (float) $bahan->fresh()->stok);
        $this->assertSame('Dibatalkan', $pesanan->fresh()->status);
    }

    public function test_order_is_rejected_without_deducting_insufficient_stock(): void
    {
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 15]);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);

        try {
            app(PesananService::class)->buat([
                'items' => [$menu->id => 2],
                'no_meja' => 3,
                'metode_bayar' => 'QRIS',
            ], 9);
            $this->fail('The order should be rejected when stock is insufficient.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }

        $this->assertSame(15.0, (float) $bahan->fresh()->stok);
        $this->assertSame(0, Pesanan::count());
    }

    public function test_cashier_order_page_shows_aggregated_stock_shortages(): void
    {
        $this->seed(KategoriMenuSeeder::class);
        $kasir = User::create([
            'nama' => 'Kasir Uji',
            'username' => 'kasir-uji',
            'password' => Hash::make('Password123'),
            'role' => 'Kasir',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu UHT', 'satuan' => 'ml', 'stok' => 300]);
        $menu = Menu::create([
            'nama_menu' => 'Latte',
            'kategori' => 'Minuman',
            'harga_jual' => 28000,
            'status' => 'Aktif',
        ]);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 200]);
        $menuLain = Menu::create([
            'nama_menu' => 'Cappuccino',
            'kategori' => 'Minuman',
            'harga_jual' => 28000,
            'status' => 'Aktif',
        ]);
        Resep::create(['menu_id' => $menuLain->id, 'bahan_id' => $bahan->id, 'takaran' => 100]);

        $this->actingAs($kasir)
            ->from(route('kasir.pesanan.baru'))
            ->post(route('kasir.pesanan.simpan'), [
                'items' => [$menu->id => 1, $menuLain->id => 2],
                'no_meja' => 5,
                'metode_bayar' => 'QRIS',
            ])
            ->assertRedirect(route('kasir.pesanan.baru'))
            ->assertSessionHas('order_stock_shortages', [[
                'nama_bahan' => 'Susu UHT',
                'dibutuhkan' => 400.0,
                'tersedia' => 300.0,
                'satuan' => 'ml',
            ]]);

        $this->get(route('kasir.pesanan.baru'))
            ->assertOk()
            ->assertSee('Pesanan ditolak. Bahan tidak cukup:')
            ->assertDontSee('order-category-filter')
            ->assertSee('400 ml')
            ->assertSee('300 ml');
        $this->assertSame(300.0, (float) $bahan->fresh()->stok);
        $this->assertSame(0, Pesanan::count());
    }

    public function test_order_aggregates_shared_ingredient_requirements_across_menu_items(): void
    {
        $bahan = Bahan::create(['nama_bahan' => 'Biji kopi', 'satuan' => 'g', 'stok' => 15]);
        $kopi = Menu::create(['nama_menu' => 'Kopi', 'harga_jual' => 18000, 'status' => 'Aktif']);
        $latte = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $kopi->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);
        Resep::create(['menu_id' => $latte->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);

        try {
            app(PesananService::class)->buat([
                'items' => [$kopi->id => 1, $latte->id => 1],
                'no_meja' => 2,
                'metode_bayar' => 'Tunai',
            ], 9);
            $this->fail('The order should aggregate shared ingredient requirements.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Biji kopi', $exception->errors()['items'][0]);
            $this->assertStringContainsString('20,000 g', $exception->errors()['items'][0]);
        }

        $this->assertSame(15.0, (float) $bahan->fresh()->stok);
        $this->assertSame(0, Pesanan::count());
    }

    public function test_staff_routes_are_restricted_by_role(): void
    {
        $kasir = new User(['nama' => 'Kasir', 'role' => 'Kasir']);
        $manajer = new User(['nama' => 'Manajer', 'role' => 'Manajer']);

        $this->actingAs($kasir)->get(route('manajer.bahan'))->assertForbidden();
        $this->actingAs($manajer)->get(route('kasir.pesanan.baru'))->assertForbidden();
    }

    public function test_menu_without_recipe_is_not_shown_as_active_in_cashier_list(): void
    {
        $kasir = User::create([
            'nama' => 'Kasir',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Kasir',
        ]);
        $steak = Menu::create([
            'nama_menu' => 'Steak',
            'kategori' => 'Makanan',
            'harga_jual' => 100000,
            'status' => 'Aktif',
        ]);

        $this->actingAs($kasir)
            ->get(route('kasir.menu'))
            ->assertOk()
            ->assertSee('Steak')
            ->assertSee('Nonaktif');

        $this->assertSame('Nonaktif', $steak->fresh()->status);
    }

    public function test_cashier_menu_order_places_inactive_or_without_recipe_menus_last(): void
    {
        $kasir = User::create([
            'nama' => 'Kasir',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Kasir',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 100]);
        Menu::create([
            'nama_menu' => 'Steak',
            'kategori' => 'Makanan',
            'harga_jual' => 100000,
            'status' => 'Nonaktif',
        ]);
        $aktif = Menu::create([
            'nama_menu' => 'Teh Lemon',
            'kategori' => 'Minuman',
            'harga_jual' => 18000,
            'status' => 'Aktif',
        ]);
        Resep::create(['menu_id' => $aktif->id, 'bahan_id' => $bahan->id, 'takaran' => 20]);
        Menu::create([
            'nama_menu' => 'Mocha',
            'kategori' => 'Minuman',
            'harga_jual' => 32000,
            'status' => 'Habis',
        ]);

        $this->actingAs($kasir)
            ->get(route('kasir.pesanan.baru'))
            ->assertOk()
            ->assertSeeInOrder(['Teh Lemon', 'Mocha', 'Steak']);
    }

    public function test_cashier_order_page_refreshes_sold_out_menu_when_ingredient_stock_is_available(): void
    {
        $kasir = User::create([
            'nama' => 'Kasir',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Kasir',
        ]);
        $bahan = Bahan::create([
            'nama_bahan' => 'Susu',
            'satuan' => 'ml',
            'stok' => 100,
        ]);
        $menu = Menu::create([
            'nama_menu' => 'Latte',
            'kategori' => 'Minuman',
            'harga_jual' => 25000,
            'status' => 'Habis',
        ]);
        Resep::create([
            'menu_id' => $menu->id,
            'bahan_id' => $bahan->id,
            'takaran' => 20,
        ]);

        $this->actingAs($kasir)
            ->get(route('kasir.pesanan.baru'))
            ->assertOk();

        $this->assertSame('Aktif', $menu->fresh()->status);
    }

    public function test_cashier_and_manager_screens_render_with_live_laravel_data(): void
    {
        $this->seed(KategoriMenuSeeder::class);
        $kasir = User::create([
            'nama' => 'Kasir Uji',
            'username' => 'kasir-uji',
            'password' => Hash::make('Password123'),
            'role' => 'Kasir',
        ]);
        $manajer = new User(['nama' => 'Manajer Uji', 'role' => 'Manajer']);
        $bahan = Bahan::create(['nama_bahan' => 'Biji kopi', 'satuan' => 'g', 'stok' => 100]);
        $menu = Menu::create(['nama_menu' => 'Kopi Senja', 'harga_jual' => 20000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);

        $this->actingAs($kasir)
            ->get(route('kasir.pesanan.baru'))
            ->assertOk()
            ->assertSee('Kopi Senja')
            ->assertSee('<table class="order-menu-table">', false)
            ->assertSee('Minuman')
            ->assertDontSee('order-category-filter')
            ->assertSee('type="radio" name="metode_bayar" value="Tunai"', false)
            ->assertSee('type="radio" name="metode_bayar" value="QRIS"', false)
            ->assertSee('Reset Password Pelanggan')
            ->assertSee('Ganti Password')
            ->assertDontSee('<div class="staff-role">Kasir</div>', false)
            ->assertDontSee('HPP');

        $this->get(route('kasir.pesanan.index'))
            ->assertOk()
            ->assertDontSee('Reset password pelanggan');

        $pesanan = app(PesananService::class)->buat([
            'items' => [$menu->id => 1],
            'no_meja' => 1,
            'metode_bayar' => 'Tunai',
        ], $kasir->id);
        $this->actingAs($kasir)
            ->get(route('kasir.struk', $pesanan))
            ->assertOk()
            ->assertSee('Struk Pesanan #0001');

        Bahan::create([
            'nama_bahan' => 'Susu UHT',
            'satuan' => 'ml',
            'stok' => 50,
            'batas_minimum' => 100,
        ]);

        foreach ([
            'manajer.bahan',
            'manajer.menu',
            'manajer.resep',
            'manajer.stok-masuk',
            'manajer.batas-minimum',
            'manajer.hpp-margin',
            'manajer.laporan',
        ] as $routeName) {
            $this->actingAs($manajer)->get(route($routeName))->assertOk();
        }
        $this->actingAs($manajer)
            ->get(route('dashboard'))
            ->assertRedirect(route('manajer.dashboard'));
        $this->actingAs($manajer)
            ->get(route('manajer.dashboard'))
            ->assertOk()
            ->assertSee('Dashboard')
            ->assertSee('Rp23.100')
            ->assertSee('Jumlah pesanan hari ini')
            ->assertSee('1 menu siap dijual')
            ->assertSee('Bahan menipis')
            ->assertSee('Susu UHT')
            ->assertSee('50 ml')
            ->assertSee('100 ml')
            ->assertSee('Penjualan per menu')
            ->assertSee('Kopi Senja')
            ->assertSeeInOrder(['Dashboard', 'Bahan', 'Menu', 'Resep'])
            ->assertDontSee('Akses cepat');
        $this->actingAs($manajer)
            ->get(route('manajer.bahan'))
            ->assertSee('Ganti Password');
    }

    public function test_sales_report_shows_per_menu_servings_and_the_overall_total(): void
    {
        $kasir = User::create([
            'nama' => 'Kasir',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Kasir',
        ]);
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '082222222222',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 100]);
        $cappuccino = Menu::create(['nama_menu' => 'Cappuccino', 'harga_jual' => 28000, 'status' => 'Aktif']);
        $kentangGoreng = Menu::create(['nama_menu' => 'Kentang Goreng', 'harga_jual' => 25000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $cappuccino->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);
        Resep::create(['menu_id' => $kentangGoreng->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);

        $this->actingAs($kasir)
            ->post(route('kasir.pesanan.simpan'), [
                'items' => [$cappuccino->id => 2, $kentangGoreng->id => 1],
                'no_meja' => 2,
                'metode_bayar' => 'Tunai',
            ])
            ->assertRedirect();

        $this->actingAs($manager)
            ->get(route('manajer.laporan'))
            ->assertOk()
            ->assertSee('<td class="table-primary">Cappuccino</td><td>2</td>', false)
            ->assertSee('<td class="table-primary">Kentang Goreng</td><td>1</td>', false)
            ->assertSee('<th>Total</th>', false)
            ->assertSee('<th>3</th>', false)
            ->assertSee('<th>Rp81.000</th>', false);
    }

    public function test_manager_minimum_stock_page_shows_status_and_separate_units(): void
    {
        $aman = Bahan::create([
            'nama_bahan' => 'Biji kopi',
            'satuan' => 'g',
            'stok' => 2400,
            'batas_minimum' => 500,
        ]);
        $menipis = Bahan::create([
            'nama_bahan' => 'Susu UHT',
            'satuan' => 'ml',
            'stok' => 300,
            'batas_minimum' => 1000,
        ]);
        $manajer = new User(['nama' => 'Manajer Uji', 'role' => 'Manajer']);

        $this->actingAs($manajer)
            ->get(route('manajer.batas-minimum'))
            ->assertOk()
            ->assertSee('Batas Minimum dan Bahan Menipis')
            ->assertSee('Status')
            ->assertSee('Aman')
            ->assertSee('Menipis')
            ->assertSee('form="batas-minimum-'.$aman->id.'"', false)
            ->assertSee('form="batas-minimum-'.$menipis->id.'"', false)
            ->assertSee('max="999999999"', false)
            ->assertSee('g')
            ->assertSee('ml');

        $this->from(route('manajer.batas-minimum'))
            ->actingAs($manajer)
            ->put(route('manajer.batas-minimum.update', $menipis), ['batas_minimum' => 250])
            ->assertRedirect(route('manajer.batas-minimum'));

        $this->assertSame(250.0, (float) $menipis->fresh()->batas_minimum);

        $this->from(route('manajer.batas-minimum'))
            ->actingAs($manajer)
            ->put(route('manajer.batas-minimum.update', $menipis), ['batas_minimum' => '1000000000'])
            ->assertRedirect(route('manajer.batas-minimum'))
            ->assertSessionHasErrors('batas_minimum');

        $this->assertSame(250.0, (float) $menipis->fresh()->batas_minimum);
    }

    public function test_manager_dashboard_hides_empty_low_stock_panel(): void
    {
        $manajer = new User(['nama' => 'Manajer Uji', 'role' => 'Manajer']);
        $this->actingAs($manajer)
            ->get(route('manajer.dashboard'))
            ->assertOk()
            ->assertSee('Bahan menipis')
            ->assertDontSee('<h2>Bahan menipis</h2>', false)
            ->assertDontSee('Tidak ada bahan menipis.');
    }

    public function test_saving_menu_refreshes_its_status_from_current_ingredient_stock(): void
    {
        $this->seed(KategoriMenuSeeder::class);
        $bahan = Bahan::create(['nama_bahan' => 'Biji kopi', 'satuan' => 'g', 'stok' => 5]);
        $menu = Menu::create(['nama_menu' => 'Kopi Senja', 'harga_jual' => 20000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);

        $this->actingAs(new User(['nama' => 'Manajer Uji', 'role' => 'Manajer']))
            ->put(route('manajer.menu.update', $menu), [
                'nama_menu' => 'Kopi Senja',
                'kategori' => 'Minuman',
                'harga_jual' => 20000,
            ])
            ->assertRedirect();

        $this->assertSame('Habis', $menu->fresh()->status);
    }

    public function test_cashier_reset_password_normalizes_customer_phone(): void
    {
        $this->seed(DatabaseSeeder::class);
        $pelanggan = User::where('no_hp', '081234567890')->firstOrFail();

        $kasir = new User(['nama' => 'Kasir Uji', 'role' => 'Kasir']);
        $this->actingAs($kasir)
            ->post(route('kasir.reset-password.simpan'), [
                'no_hp' => '+62 812-3456-7890',
                'aksi' => 'cari',
            ])
            ->assertRedirect(route('kasir.reset-password'))
            ->assertSessionHas('kasir.reset_password.no_hp', '081234567890');

        $this->get(route('kasir.reset-password'))
            ->assertOk()
            ->assertSee('Akun ditemukan: 081234567890');

        $response = $this->post(route('kasir.reset-password.simpan'), [
            'no_hp' => '081234567890',
            'aksi' => 'reset',
        ]);

        $response->assertRedirect(route('kasir.reset-password'))
            ->assertSessionHas('reset_pelanggan', '081234567890')
            ->assertSessionMissing('kasir.reset_password.no_hp')
            ->assertSessionHas('password_sementara', function ($passwordSementara) use ($pelanggan) {
                return Hash::check($passwordSementara, $pelanggan->fresh()->password);
            });
        $this->assertTrue((bool) $pelanggan->fresh()->wajib_ganti_password);
    }

    public function test_cashier_reset_password_rejects_invalid_phone_number(): void
    {
        $this->actingAs(new User(['nama' => 'Kasir Uji', 'role' => 'Kasir']))
            ->post(route('kasir.reset-password.simpan'), ['no_hp' => '0812invalid', 'aksi' => 'cari'])
            ->assertSessionHasErrors('no_hp');
    }

    public function test_cashier_cannot_reset_password_without_searching_for_account(): void
    {
        User::create([
            'nama' => 'Pelanggan Uji',
            'no_hp' => '081234567890',
            'password' => Hash::make('PasswordLama123'),
            'role' => 'Pelanggan',
        ]);

        $this->actingAs(new User(['nama' => 'Kasir Uji', 'role' => 'Kasir']))
            ->post(route('kasir.reset-password.simpan'), [
                'no_hp' => '081234567890',
                'aksi' => 'reset',
            ])
            ->assertSessionHasErrors('no_hp');
    }

    public function test_database_seeder_creates_demo_customer_without_resetting_it_on_repeat_runs(): void
    {
        $this->seed(DatabaseSeeder::class);
        $pelanggan = User::where('no_hp', '081234567890')->firstOrFail();

        $this->assertSame('Pelanggan', $pelanggan->role);
        $this->assertSame('Pelanggan Demo', $pelanggan->nama);
        $this->assertTrue(Hash::check('Pelanggan123', $pelanggan->password));

        $pelanggan->password = Hash::make('PasswordYangDiubah123');
        $pelanggan->save();
        $this->seed(DatabaseSeeder::class);

        $this->assertTrue(Hash::check('PasswordYangDiubah123', $pelanggan->fresh()->password));
        $this->assertSame(1, User::where('no_hp', '081234567890')->count());
    }

    public function test_supplier_prices_update_known_ingredients_only(): void
    {
        $bahan = Bahan::create([
            'nama_bahan' => 'Biji kopi',
            'satuan' => 'g',
            'stok' => 100,
            'harga_per_satuan' => 90,
        ]);
        config([
            'services.supplier.url' => 'https://supplier.example.test/prices',
            'services.supplier.api_key' => 'test-key',
            'services.supplier.timeout' => 5,
        ]);
        Http::fake([
            'supplier.example.test/prices' => Http::response([
                'diperbarui' => 'Harga berhasil diperbarui.',
                'data' => [
                    ['kode' => 'BH001', 'nama' => 'Biji kopi', 'satuan_dasar' => 'g', 'harga_per_satuan' => 125],
                    ['kode' => 'BH999', 'nama' => 'Bahan tidak dikenal', 'satuan_dasar' => 'pcs', 'harga_per_satuan' => 200],
                ],
            ]),
        ]);

        $result = app(SupplierService::class)->sinkron();

        $this->assertTrue($result['ok']);
        $this->assertSame(125.0, (float) $bahan->fresh()->harga_per_satuan);
        $this->assertNotNull($bahan->fresh()->harga_diperbarui_at);
        Http::assertSent(fn (ClientRequest $request) => $request->hasHeader('X-API-Key', 'test-key'));
    }

    public function test_supplier_unit_mismatch_keeps_last_price(): void
    {
        $bahan = Bahan::create([
            'nama_bahan' => 'Biji kopi',
            'satuan' => 'g',
            'stok' => 100,
            'harga_per_satuan' => 90,
        ]);
        config([
            'services.supplier.url' => 'https://supplier.example.test/prices',
            'services.supplier.api_key' => 'test-key',
            'services.supplier.timeout' => 5,
        ]);
        Http::fake([
            'supplier.example.test/prices' => Http::response([
                'data' => [
                    ['kode' => 'BH001', 'nama' => 'Biji kopi', 'satuan_dasar' => 'ml', 'harga_per_satuan' => 125],
                ],
            ]),
        ]);

        $result = app(SupplierService::class)->sinkron();

        $this->assertFalse($result['ok']);
        $this->assertSame(90.0, (float) $bahan->fresh()->harga_per_satuan);
        $this->assertNull($bahan->fresh()->harga_diperbarui_at);
    }

    public function test_missing_supplier_configuration_keeps_last_price(): void
    {
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 20, 'harga_per_satuan' => 42]);
        config(['services.supplier.url' => null, 'services.supplier.api_key' => null]);

        $result = app(SupplierService::class)->sinkron();

        $this->assertFalse($result['ok']);
        $this->assertSame(42.0, (float) $bahan->fresh()->harga_per_satuan);
    }

    public function test_staff_with_temporary_password_must_change_it_first(): void
    {
        $kasir = new User(['nama' => 'Kasir', 'role' => 'Kasir', 'wajib_ganti_password' => true]);

        $this->actingAs($kasir)
            ->get(route('dashboard'))
            ->assertRedirect(route('password.change'));
    }

    public function test_manager_can_add_material_and_record_stock_in(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $this->actingAs($manager);

        $this->post(route('manajer.bahan.simpan'), [
            'nama_bahan' => 'Susu UHT',
            'satuan' => 'ml',
            'batas_minimum' => 100,
            'harga_per_satuan' => 12,
        ])->assertRedirect();

        $bahan = Bahan::where('nama_bahan', 'Susu UHT')->firstOrFail();
        $this->assertSame(0.0, (float) $bahan->stok);

        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Habis']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 20]);

        $this->post(route('manajer.stok-masuk.simpan'), [
            'bahan_id' => $bahan->id,
            'tanggal' => '2026-11-15',
            'jumlah' => 100,
            'jenis' => 'Masuk',
        ])->assertRedirect();

        $this->assertSame(100.0, (float) $bahan->fresh()->stok);
        $this->assertDatabaseHas('stok_masuk', ['bahan_id' => $bahan->id, 'jumlah' => 100]);
        $this->get(route('manajer.stok-masuk'))->assertSee('<td>100 ml</td>', false);
        $this->assertSame('Aktif', $menu->fresh()->status);
        $this->assertDatabaseHas('stok_masuk', ['bahan_id' => $bahan->id, 'user_id' => $manager->id]);
    }

    public function test_manager_can_reduce_stock_manually_and_cannot_reduce_below_zero(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create([
            'nama_bahan' => 'Susu',
            'satuan' => 'ml',
            'stok' => 100,
        ]);

        $this->actingAs($manager)
            ->post(route('manajer.stok-masuk.simpan'), [
                'bahan_id' => $bahan->id,
                'tanggal' => '2026-11-24',
                'jumlah' => 30,
                'jenis' => 'Keluar',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Stok berhasil dikurangi.');

        $this->assertSame(70.0, (float) $bahan->fresh()->stok);

        $this->post(route('manajer.stok-masuk.simpan'), [
            'bahan_id' => $bahan->id,
            'tanggal' => '2026-11-24',
            'jumlah' => 71,
            'jenis' => 'Keluar',
        ])
            ->assertRedirect()
            ->assertSessionHasErrors('jumlah');

        $this->assertSame(70.0, (float) $bahan->fresh()->stok);
    }

    public function test_manager_can_update_but_cannot_delete_unused_material(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create([
            'nama_bahan' => 'Susu',
            'satuan' => 'ml',
            'stok' => 0,
            'harga_per_satuan' => 10,
        ]);

        $editResponse = $this->actingAs($manager)
            ->get(route('manajer.bahan', ['edit_bahan_id' => $bahan->id]))
            ->assertOk()
            ->assertSee('<h2>Tambah bahan</h2>', false)
            ->assertSee('<h2>Ubah bahan: Susu</h2>', false)
            ->assertSee('name="batas_minimum" value="0"', false)
            ->assertSee('name="harga_per_satuan" value="10"', false);
        $this->assertLessThan(
            strpos($editResponse->getContent(), '<h2>Ubah bahan: Susu</h2>'),
            strpos($editResponse->getContent(), '<h2>Tambah bahan</h2>'),
        );

        $this->actingAs($manager)
            ->get(route('manajer.bahan'))
            ->assertOk()
            ->assertSee('Ubah')
            ->assertDontSee('Hapus');

        $this->put(route('manajer.bahan.update', $bahan), [
            'nama_bahan' => 'Susu UHT',
            'satuan' => 'pcs',
            'batas_minimum' => 5,
            'harga_per_satuan' => 15,
        ])->assertRedirect(route('manajer.bahan'));

        $this->assertDatabaseHas('bahan', [
            'id' => $bahan->id,
            'nama_bahan' => 'Susu UHT',
            'satuan' => 'pcs',
            'batas_minimum' => 5,
            'harga_per_satuan' => 15,
        ]);
        $this->assertNotNull($bahan->fresh()->harga_diperbarui_at);
        $this->get(route('manajer.bahan'))->assertDontSee('Ubah bahan: Susu UHT');

        $this->assertDatabaseHas('bahan', ['id' => $bahan->id]);
    }

    public function test_manager_cannot_delete_material_with_history(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 50]);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);
        DB::table('stok_masuk')->insert([
            'bahan_id' => $bahan->id,
            'user_id' => $manager->id,
            'tanggal' => '2026-11-15',
            'jumlah' => 50,
        ]);

        $this->actingAs($manager)
            ->put(route('manajer.bahan.update', $bahan), [
                'nama_bahan' => 'Susu',
                'satuan' => 'g',
                'batas_minimum' => 0,
                'harga_per_satuan' => 0,
            ])
            ->assertSessionHasErrors('satuan');

        $this->get(route('manajer.bahan'))
            ->assertDontSee('Hapus');

        $this->assertDatabaseHas('bahan', ['id' => $bahan->id]);
        $this->assertDatabaseHas('resep', ['bahan_id' => $bahan->id]);
        $this->assertDatabaseHas('stok_masuk', ['bahan_id' => $bahan->id]);
        $this->assertSame('Aktif', $menu->fresh()->status);
    }

    public function test_manager_can_toggle_menu_status_from_menu_list(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 50]);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 10]);
        $menuTanpaResep = Menu::create(['nama_menu' => 'Menu Lama', 'harga_jual' => 15000, 'status' => 'Aktif']);

        $this->actingAs($manager)
            ->get(route('manajer.bahan'))
            ->assertOk()
            ->assertDontSee('Nonaktifkan')
            ->assertDontSee('Aktifkan');

        $this->get(route('manajer.menu'))
            ->assertOk()
            ->assertSee('Nonaktifkan')
            ->assertSee('Menu Lama')
            ->assertSee('disabled title="Tambahkan resep sebelum mengaktifkan menu."', false);

        $this->patch(route('manajer.menu.status', $menuTanpaResep))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame('Nonaktif', $menuTanpaResep->fresh()->status);

        $this->patch(route('manajer.menu.status', $menu))
            ->assertRedirect();
        $this->assertSame('Nonaktif', $menu->fresh()->status);
        $this->get(route('manajer.menu'))->assertSee('Aktifkan');

        $this->patch(route('manajer.menu.status', $menu))
            ->assertRedirect();
        $this->assertSame('Aktif', $menu->fresh()->status);
    }

    public function test_materials_have_no_status_and_can_be_added_to_recipes_and_stock_entries(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml']);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Habis']);
        $this->actingAs($manager);

        $this->get(route('manajer.menu'))
            ->assertOk()
            ->assertSee('Latte');
        $this->get(route('manajer.resep', ['menu_id' => $menu->id]))
            ->assertOk()
            ->assertSee('data-name="Susu"', false);
        $this->get(route('manajer.stok-masuk'))
            ->assertOk()
            ->assertSee('Susu');

        $this->post(route('manajer.resep.simpan'), [
            'menu_id' => $menu->id,
            'bahan' => [$bahan->id => 10],
        ])->assertRedirect();
        $this->assertDatabaseHas('resep', ['menu_id' => $menu->id, 'bahan_id' => $bahan->id]);

        $this->post(route('manajer.stok-masuk.simpan'), [
            'bahan_id' => $bahan->id,
            'tanggal' => '2026-11-15',
            'jumlah' => 10,
            'jenis' => 'Masuk',
        ])->assertRedirect();
        $this->assertDatabaseHas('stok_masuk', ['bahan_id' => $bahan->id]);
    }

    public function test_manager_can_create_menu_and_add_its_recipe_from_separate_pages(): void
    {
        $this->seed(KategoriMenuSeeder::class);
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create([
            'nama_bahan' => 'Susu',
            'satuan' => 'ml',
            'stok' => 100,
        ]);
        $this->actingAs($manager);

        $this->get(route('manajer.menu'))
            ->assertOk()
            ->assertSee('<option value="Minuman"', false)
            ->assertSee('<option value="Makanan"', false)
            ->assertDontSee('<option>Kopi</option>', false)
            ->assertSee('Tambah menu')
            ->assertDontSee('Formula resep');

        $this->from(route('manajer.menu'))->post(route('manajer.menu.simpan'), [
            'nama_menu' => 'Menu Kategori Invalid',
            'kategori' => 'Kopi',
            'harga_jual' => 10000,
        ])->assertSessionHasErrors('kategori');

        $this->post(route('manajer.menu.simpan'), [
            'nama_menu' => 'Latte',
            'kategori' => 'Minuman',
            'harga_jual' => 25000,
        ])->assertSessionHasNoErrors();

        $menu = Menu::where('nama_menu', 'Latte')->firstOrFail();
        $menuUrl = route('manajer.menu');
        $resepUrl = route('manajer.resep', ['menu_id' => $menu->id]);
        $this->assertSame('Nonaktif', $menu->status);

        $this->get($menuUrl)
            ->assertOk()
            ->assertSee('Latte')
            ->assertSee('Nonaktif')
            ->assertSee('Belum ada resep')
            ->assertSee('disabled title="Tambahkan resep sebelum mengaktifkan menu."', false)
            ->assertSee($resepUrl)
            ->assertDontSee('Resep belum dibuat untuk menu ini.');
        $this->patch(route('manajer.menu.status', $menu))
            ->assertRedirect($menuUrl)
            ->assertSessionHas('error');
        $this->assertSame('Nonaktif', $menu->fresh()->status);
        $this->get($resepUrl)
            ->assertOk()
            ->assertSee('Resep belum dibuat untuk menu ini.');

        $this->from($resepUrl)
            ->post(route('manajer.resep.simpan'), [
                'menu_id' => $menu->id,
                'bahan' => [],
            ])
            ->assertRedirect($resepUrl)
            ->assertSessionHasErrors('bahan');

        $this->post(route('manajer.resep.simpan'), [
            'menu_id' => $menu->id,
            'bahan' => [$bahan->id => 20],
        ])->assertRedirect($resepUrl);

        $this->assertDatabaseHas('resep', [
            'menu_id' => $menu->id,
            'bahan_id' => $bahan->id,
            'takaran' => 20,
        ]);
        $this->assertSame('Aktif', $menu->fresh()->status);
        $this->get($resepUrl)
            ->assertOk()
            ->assertSee('Susu')
            ->assertSee('Simpan')
            ->assertDontSee('Resep belum dibuat untuk menu ini.');
        $this->get($menuUrl)->assertSee('1 bahan');
    }

    public function test_manager_can_edit_menu_in_separate_panel_and_form_closes_after_save(): void
    {
        $this->seed(KategoriMenuSeeder::class);
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Aktif']);

        $editResponse = $this->actingAs($manager)
            ->get(route('manajer.menu', ['edit_menu_id' => $menu->id]))
            ->assertOk()
            ->assertSee('<h2>Tambah menu</h2>', false)
            ->assertSee('<h2>Ubah menu: Latte</h2>', false)
            ->assertSee('name="harga_jual" value="25000"', false)
            ->assertDontSee('25000,00', false);
        $this->assertLessThan(
            strpos($editResponse->getContent(), '<h2>Ubah menu: Latte</h2>'),
            strpos($editResponse->getContent(), '<h2>Tambah menu</h2>'),
        );

        $this->put(route('manajer.menu.update', $menu), [
            'nama_menu' => 'Latte Spesial',
            'kategori' => 'Minuman',
            'harga_jual' => 27000,
        ])->assertRedirect(route('manajer.menu'));

        $this->assertDatabaseHas('menu', [
            'id' => $menu->id,
            'nama_menu' => 'Latte Spesial',
            'harga_jual' => 27000,
        ]);
        $this->get(route('manajer.menu'))->assertDontSee('Ubah menu: Latte Spesial');
    }

    public function test_manager_can_delete_menu_without_order_history_and_its_recipe(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 100]);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 20]);

        $this->actingAs($manager)
            ->get(route('manajer.menu'))
            ->assertOk()
            ->assertDontSee('Hapus');

        $this->delete(route('manajer.menu.hapus', $menu))
            ->assertRedirect(route('manajer.menu'));

        $this->assertDatabaseMissing('menu', ['id' => $menu->id]);
        $this->assertDatabaseMissing('resep', ['menu_id' => $menu->id]);
    }

    public function test_manager_cannot_delete_menu_in_order_history(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Aktif']);
        $pesanan = Pesanan::create([
            'no_meja' => 1,
            'metode_bayar' => 'Tunai',
            'status' => 'Selesai',
            'subtotal' => 25000,
            'service_charge' => 1250,
            'pajak' => 2625,
            'total_bayar' => 28875,
        ]);
        DB::table('detail_pesanan')->insert([
            'pesanan_id' => $pesanan->id,
            'menu_id' => $menu->id,
            'jumlah' => 1,
            'harga_saat_transaksi' => 25000,
            'nama_menu' => 'Latte',
        ]);

        $this->actingAs($manager)
            ->get(route('manajer.menu'))
            ->assertOk()
            ->assertDontSee('Hapus')
            ->assertDontSee('Tidak dapat dihapus: ada riwayat pesanan.');

        $this->actingAs($manager)
            ->delete(route('manajer.menu.hapus', $menu))
            ->assertRedirect(route('manajer.menu'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('menu', ['id' => $menu->id]);
        $this->assertDatabaseHas('detail_pesanan', ['menu_id' => $menu->id]);
    }

    public function test_manager_can_delete_whole_recipe_and_menu_becomes_nonactive(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 100]);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Aktif']);
        Resep::create(['menu_id' => $menu->id, 'bahan_id' => $bahan->id, 'takaran' => 20]);

        $this->actingAs($manager)
            ->get(route('manajer.resep', ['menu_id' => $menu->id]))
            ->assertOk()
            ->assertDontSee('Hapus')
            ->assertSee('Aksi')
            ->assertSee('Simpan');

        $this->actingAs($manager)
            ->delete(route('manajer.resep.hapus', $menu))
            ->assertRedirect(route('manajer.resep', ['menu_id' => $menu->id]));

        $this->assertDatabaseMissing('resep', ['menu_id' => $menu->id]);
        $this->assertSame('Nonaktif', $menu->fresh()->status);
    }

    public function test_manager_can_update_one_recipe_measurement(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create([
            'nama_bahan' => 'Susu',
            'satuan' => 'ml',
            'stok' => 100,
            'batas_minimum' => 0,
            'harga_per_satuan' => 0,
        ]);
        $menu = Menu::create([
            'nama_menu' => 'Latte',
            'kategori' => 'Kopi',
            'harga_jual' => 25000,
            'status' => 'Aktif',
        ]);
        Resep::create([
            'menu_id' => $menu->id,
            'bahan_id' => $bahan->id,
            'takaran' => 20,
        ]);

        $this->actingAs($manager)
            ->post(route('manajer.resep.takaran.simpan'), [
                'menu_id' => $menu->id,
                'bahan_id' => $bahan->id,
                'bahan' => [$bahan->id => 35],
            ])
            ->assertRedirect(route('manajer.resep', ['menu_id' => $menu->id]))
            ->assertSessionHas('success', 'Takaran bahan berhasil disimpan.');

        $this->assertDatabaseHas('resep', [
            'menu_id' => $menu->id,
            'bahan_id' => $bahan->id,
            'takaran' => 35,
        ]);
    }

    public function test_manager_can_save_recipe_without_stock_and_receives_availability_message(): void
    {
        $manager = User::create([
            'nama' => 'Manajer',
            'no_hp' => '081111111111',
            'password' => Hash::make('password'),
            'role' => 'Manajer',
        ]);
        $bahan = Bahan::create(['nama_bahan' => 'Susu', 'satuan' => 'ml', 'stok' => 0]);
        $menu = Menu::create(['nama_menu' => 'Latte', 'harga_jual' => 25000, 'status' => 'Habis']);

        $this->actingAs($manager)
            ->post(route('manajer.resep.simpan'), [
                'menu_id' => $menu->id,
                'bahan' => [$bahan->id => 20],
            ])
            ->assertRedirect(route('manajer.resep', ['menu_id' => $menu->id]))
            ->assertSessionHas('success', 'Resep berhasil disimpan, tetapi status menu tetap Habis karena stok bahan belum mencukupi.');

        $this->assertDatabaseHas('resep', ['menu_id' => $menu->id, 'bahan_id' => $bahan->id]);
        $this->assertSame('Habis', $menu->fresh()->status);
    }
}
