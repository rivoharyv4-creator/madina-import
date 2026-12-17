<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ModuleDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('email', 'manager@madina-import.mg')->firstOrFail());
    }

    private function stockOrder(): array
    {
        $product = DB::table('inventory_products')->whereNull('deleted_at')->where('quantity', '>=', 2)->first();
        $this->assertNotNull($product);
        $orderId = DB::table('orders')->insertGetId([
            'number' => 'MI-DELETE-TEST', 'client_id' => DB::table('clients')->value('id'),
            'manager_id' => User::where('email', 'manager@madina-import.mg')->value('id'),
            'origin' => 'directe', 'ordered_at' => today(), 'status' => 'confirmee',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert(['order_id' => $orderId, 'inventory_product_id' => $product->id, 'name' => $product->name, 'quantity' => 2, 'client_total' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inventory_products')->where('id', $product->id)->update(['quantity' => (float) $product->quantity - 2, 'available_quantity' => max(0, (float) $product->quantity - 2 - (float) $product->reserved_quantity)]);

        return [$orderId, $product];
    }

    public function test_deleting_a_stock_order_restores_quantity_and_updates_dashboard(): void
    {
        [$orderId, $product] = $this->stockOrder();
        $before = DB::table('orders')->whereNotIn('status', ['livre', 'cloture', 'annule'])->count();

        $this->delete("/modules/commandes/{$orderId}")->assertRedirect('/modules/commandes');

        $this->assertDatabaseMissing('orders', ['id' => $orderId]);
        $this->assertDatabaseMissing('order_items', ['order_id' => $orderId]);
        $this->assertEquals((float) $product->quantity, (float) DB::table('inventory_products')->where('id', $product->id)->value('quantity'));
        $this->assertDatabaseHas('stock_movements', ['inventory_product_id' => $product->id, 'type' => 'entree', 'notes' => 'Restauration commande MI-DELETE-TEST']);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => 'orders', 'auditable_id' => $orderId, 'event' => 'commandes.supprime']);
        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->component('Dashboard')->where('counts.orders', $before - 1));
    }

    public function test_deleting_an_invoice_keeps_stock_until_the_order_is_deleted(): void
    {
        [$orderId, $product] = $this->stockOrder();
        $invoiceId = DB::table('invoices')->insertGetId(['number' => 'FA-DELETE-TEST', 'order_id' => $orderId, 'client_id' => DB::table('orders')->where('id', $orderId)->value('client_id'), 'type' => 'produits', 'status' => 'finale', 'issued_at' => today(), 'subtotal' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $deducted = DB::table('inventory_products')->where('id', $product->id)->value('quantity');

        $this->delete("/modules/commandes/{$orderId}")->assertSessionHasErrors('delete');
        $this->delete("/modules/factures/{$invoiceId}")->assertRedirect('/modules/factures');

        $this->assertDatabaseMissing('invoices', ['id' => $invoiceId]);
        $this->assertEquals((float) $deducted, (float) DB::table('inventory_products')->where('id', $product->id)->value('quantity'));
        $this->delete("/modules/commandes/{$orderId}")->assertRedirect('/modules/commandes');
        $this->assertEquals((float) $product->quantity, (float) DB::table('inventory_products')->where('id', $product->id)->value('quantity'));
    }

    public function test_other_modules_cannot_be_deleted(): void
    {
        $quoteId = DB::table('quotes')->value('id');
        $this->delete("/modules/devis/{$quoteId}")->assertNotFound();
        $this->assertDatabaseHas('quotes', ['id' => $quoteId]);
    }

    public function test_invoice_with_payment_cannot_be_deleted(): void
    {
        $invoiceId = DB::table('client_payments')->whereNotNull('invoice_id')->value('invoice_id');
        $this->assertNotNull($invoiceId);

        $this->delete("/modules/factures/{$invoiceId}")->assertSessionHasErrors('delete');

        $this->assertDatabaseHas('invoices', ['id' => $invoiceId]);
    }
}
