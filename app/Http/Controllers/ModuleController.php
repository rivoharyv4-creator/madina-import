<?php

namespace App\Http\Controllers;

use App\Exports\StyledModuleExport;
use App\Http\Requests\StoreModuleRequest;
use App\Services\BusinessCalculator;
use App\Services\MadinaRevenueCalculator;
use App\Services\NumberSequenceService;
use App\Services\PersistentStorageService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

class ModuleController extends Controller
{
    private array $itemFieldsCache = [];

    public function __construct(private readonly PersistentStorageService $storage) {}

    private function config(string $module): array
    {
        return [
            'demandes-devis' => ['title' => 'Demandes de devis', 'table' => 'quote_requests', 'primary' => 'Nouvelle demande', 'editable' => true, 'columns' => ['request_date' => 'Date', 'client_name' => 'Client', 'client_contact' => 'Contact', 'destination' => 'Destination', 'status' => 'Statut du prospect', 'sourcing_priority' => 'Priorité sourcing', 'assigned_to' => 'Assigné à', 'quote_id' => 'Devis lié']],
            'clients' => ['title' => 'Clients', 'table' => 'clients', 'primary' => 'Nouveau client', 'editable' => true, 'columns' => ['number' => 'N° client', 'name' => 'Client', 'contact' => 'Contact', 'type' => 'Type', 'credit_balance' => 'Solde client', 'active' => 'Statut']],
            'devis' => ['title' => 'Devis', 'table' => 'quotes', 'primary' => 'Nouveau devis', 'editable' => true, 'columns' => ['number' => 'N° devis', 'created_at' => 'Date du devis', 'client_id' => 'Client', 'total' => 'Montant', 'valid_until' => 'Validité', 'status' => 'Statut']],
            'commandes' => ['title' => 'Commandes', 'table' => 'orders', 'primary' => 'Nouvelle commande', 'editable' => true, 'columns' => ['number' => 'N° commande', 'client_id' => 'Client', 'client_total' => 'Total client', 'ordered_at' => 'Date', 'status' => 'Statut']],
            'paiements' => ['title' => 'Paiements clients', 'table' => 'client_payments', 'primary' => 'Nouveau paiement', 'editable' => true, 'columns' => ['client_id' => 'Client', 'paid_at' => 'Date', 'amount' => 'Montant', 'method' => 'Mode', 'status' => 'Statut']],
            'factures' => ['title' => 'Factures', 'table' => 'invoices', 'primary' => 'Nouvelle facture', 'editable' => true, 'columns' => ['number' => 'N° facture', 'type' => 'Type', 'subtotal' => 'Total', 'issued_at' => 'Date', 'status' => 'Statut']],
            'fournisseurs' => ['title' => 'Fournisseurs', 'table' => 'suppliers', 'primary' => 'Nouveau fournisseur', 'editable' => true, 'columns' => ['name' => 'Fournisseur', 'category' => 'Catégorie', 'contact' => 'Contact', 'quality_rating' => 'Qualité', 'active' => 'Statut']],
            'achats' => ['title' => 'Achats fournisseurs', 'table' => 'supplier_payments', 'primary' => 'Nouvel achat', 'editable' => true, 'columns' => ['supplier_id' => 'Fournisseur', 'destination_type' => 'Destination', 'paid_at' => 'Date', 'amount' => 'Montant total payé', 'method' => 'Mode', 'proof_path' => 'Justificatif', 'status' => 'Statut']],
            'logistique' => ['title' => 'Suivi Logistique', 'table' => 'shipments', 'primary' => 'Nouveau suivi logistique', 'editable' => true, 'columns' => ['shipment_type' => 'Origine', 'order_id' => 'N° commande', 'inventory_product_id' => 'Produit stock', 'tracking' => 'Tracking number', 'forwarder' => 'Transitaire', 'expected_madagascar_at' => 'Arrivage prévu', 'package_count' => 'Colis', 'cost' => 'Frais de fret', 'status' => 'Statut']],
            'stock' => ['title' => 'Stock', 'table' => 'inventory_products', 'primary' => 'Ajouter un produit', 'editable' => true, 'columns' => ['photo_path' => 'Photo', 'reference' => 'SKU', 'name' => 'Produit', 'quantity' => 'Stock', 'reserved_quantity' => 'Réservée', 'available_quantity' => 'Disponible', 'total_purchase_cost' => 'Coût total', 'sale_total' => 'Valeur de vente']],
            'catalogue' => ['title' => 'Catalogue', 'table' => 'inventory_products', 'primary' => null, 'editable' => true, 'columns' => ['photo_path' => 'Photo', 'reference' => 'SKU', 'name' => 'Produit', 'category' => 'Catégorie', 'public_availability_status' => 'Disponibilité publique', 'is_published' => 'Publication', 'is_featured' => 'Mise en avant', 'show_price' => 'Prix visible']],
            'demandes' => ['title' => 'Demandes publiques', 'table' => 'contact_requests', 'primary' => null, 'editable' => false, 'viewable' => true, 'columns' => ['name' => 'Nom', 'contact' => 'Contact', 'need' => 'Besoin', 'message' => 'Message', 'status' => 'Statut', 'created_at' => 'Reçue le']],
            'depenses' => ['title' => 'Dépenses', 'table' => 'expenses', 'primary' => 'Nouvelle dépense', 'editable' => true, 'columns' => ['spent_at' => 'Date', 'category' => 'Catégorie', 'description' => 'Description', 'type' => 'Type', 'amount' => 'Montant']],
            'salaires' => ['title' => 'Salaires et IRSA', 'table' => 'salaries', 'primary' => 'Préparer un salaire', 'editable' => true, 'related_action' => ['label' => 'Gérer les employés', 'href' => '/modules/employes'], 'columns' => ['employee_id' => 'Employé', 'month' => 'Mois', 'gross_salary' => 'Brut', 'irsa_amount' => 'IRSA', 'net_salary' => 'Net']],
            'employes' => ['title' => 'Employés', 'table' => 'employees', 'primary' => 'Nouvel employé', 'editable' => true, 'related_action' => ['label' => 'Retour aux salaires', 'href' => '/modules/salaires'], 'columns' => ['name' => 'Nom et prénom', 'position' => 'Poste', 'monthly_salary' => 'Salaire habituel', 'irsa_mode' => 'Mode IRSA', 'active' => 'Statut']],
            'fiscalite' => ['title' => 'Fiscalité', 'table' => 'tax_records', 'primary' => 'Calculer la fiscalité annuelle', 'editable' => true, 'columns' => ['fiscal_year' => 'Année', 'base_amount' => 'Bénéfice annuel', 'rate' => 'Taux', 'calculated_amount' => 'Fiscalité estimée', 'status' => 'Statut']],
            'rapports' => ['title' => 'Rapports', 'table' => 'audit_logs', 'primary' => null, 'columns' => ['event' => 'Opération', 'auditable_type' => 'Module', 'user_id' => 'Utilisateur', 'created_at' => 'Date']],
            'parametres' => ['title' => 'Paramètres', 'table' => 'users', 'primary' => null, 'columns' => ['name' => 'Utilisateur interne', 'role' => 'Rôle', 'email' => 'E-mail', 'created_at' => 'Créé le']],
        ][$module] ?? abort(404);
    }

    public function index(Request $request, string $module)
    {
        $config = $this->config($module);
        $rows = [];
        $pagination = ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 0, 'from' => null, 'to' => null];
        $filterDefinitions = $this->filterDefinitions($module);
        $activeFilters = collect($filterDefinitions)->mapWithKeys(fn ($label, $field) => [$field => $request->string('filter_'.$field)->toString()])->filter(fn ($value) => $value !== '')->all();
        $filterOptions = [];
        if (DB::getSchemaBuilder()->hasTable($config['table'])) {
            $q = $this->exportQuery($config, $request->string('q')->toString(), $activeFilters);
            $page = $q->paginate(20)->withQueryString();
            $rows = $this->decorate(collect($page->items())->map(fn ($row) => (array) $row)->all());
            if ($module === 'devis') {
                $rows = array_map(fn ($row) => [...$row, 'created_at' => $this->chinaDate($row['created_at'])], $rows);
            }
            $pagination = ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()];
            foreach ($filterDefinitions as $field => $label) {
                $values = DB::table($config['table'])->whereNotNull($field)->distinct()->orderBy($field)->pluck($field)->map(fn ($value) => ['value' => (string) $value, 'label' => $this->filterValueLabel($module, $field, $value)])->values()->all();
                $filterOptions[] = ['field' => $field, 'label' => $label, 'options' => $values];
            }
        }

        return Inertia::render('Module/Index', ['module' => $module, 'config' => $config, 'rows' => $rows, 'pagination' => $pagination, 'query' => $request->q, 'filterOptions' => $filterOptions, 'activeFilters' => $activeFilters]);
    }

    public function create(Request $request, string $module)
    {
        $config = $this->config($module);
        abort_if(! $config['primary'], 404);
        $prefill = $this->invoicePrefill($module, $request->integer('order_id'));
        $initialItems = $this->itemFields($module) ? [$this->emptyItem($module)] : [];
        if ($module === 'devis') {
            $prefill['quote_date'] = $this->quoteDate();
            [$requestPrefill,$requestItem] = $this->quoteRequestPrefill($request->integer('quote_request_id'));
            $prefill = [...$prefill, ...$requestPrefill];
            if ($requestItem) {
                $initialItems = [$requestItem];
            }
        }

        return Inertia::render('Module/Form', ['module' => $module, 'config' => $config, 'fields' => $this->fields($module), 'prefill' => $prefill, 'itemFields' => $this->itemFields($module), 'initialItems' => $initialItems, 'initialPackages' => [], 'initialSupplierProducts' => $module === 'fournisseurs' ? [] : null, 'orderProducts' => $this->orderProducts($module), 'orderTemplates' => $this->orderTemplates($module), 'quoteTemplates' => $this->quoteTemplates($module), 'company' => config('madina.company')]);
    }

    public function edit(string $module, int $id)
    {
        if ($module === 'commandes' && DB::table('orders')->where('id',$id)->whereNotNull('user_id')->exists()) {
            return redirect()->route('admin.manual-payments')->with('success','Les commandes web sont gérées depuis les paiements manuels.');
        }
        $config = $this->config($module);
        abort_unless($config['editable'] ?? false, 404);
        $query = DB::table($config['table']);
        if (DB::getSchemaBuilder()->hasColumn($config['table'], 'deleted_at')) {
            $query->whereNull('deleted_at');
        } $record = $query->find($id);
        abort_unless($record, 404);
        $values = $this->editValues($module, $record);
        $fields = array_map(function ($field) use ($values) {
            if (array_key_exists($field['name'], $values)) {
                $field['default'] = $values[$field['name']];
            } if ($field['type'] === 'file' && ! empty($values['photo_path'])) {
                $field['preview'] = '/product-photo/'.basename($values['photo_path']);
            } if ($field['name'] === 'proof' && ! empty($values['proof_path'])) {
                $field['preview'] = '/purchase-proof/'.basename($values['proof_path']);
            }

            return $field;
        }, $this->fields($module));

        return Inertia::render('Module/Form', ['module' => $module, 'config' => [...$config, 'primary' => 'Modifier '.$config['title']], 'fields' => $fields, 'recordId' => $id, 'prefill' => $module === 'devis' ? ['quote_date' => $this->chinaDate($record->created_at)] : [], 'itemFields' => $this->itemFields($module), 'initialItems' => $this->existingItems($module, $id), 'initialPackages' => $this->existingPackages($module, $id), 'initialSupplierProducts' => $this->supplierProducts($module, $id), 'orderProducts' => $this->orderProducts($module), 'orderTemplates' => $this->orderTemplates($module), 'quoteTemplates' => $this->quoteTemplates($module), 'company' => config('madina.company')]);
    }

    public function show(string $module, int $id)
    {
        if ($module === 'demandes') {
            return $this->showPublicRequest($id);
        }
        if ($module === 'logistique') {
            return $this->showShipment($id);
        }
        abort_unless($module === 'commandes', 404);

        $order = DB::table('orders')
            ->join('clients', 'clients.id', '=', 'orders.client_id')
            ->join('users', 'users.id', '=', 'orders.manager_id')
            ->whereNull('orders.deleted_at')
            ->where('orders.id', $id)
            ->select('orders.*', 'clients.name as client_name', 'clients.contact as client_contact', 'clients.address as client_address', 'users.name as manager_name')
            ->first();
        abort_unless($order, 404);

        $items = DB::table('order_items')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'order_items.supplier_id')
            ->where('order_items.order_id', $id)
            ->orderBy('order_items.id')
            ->select('order_items.*', DB::raw('COALESCE(order_items.supplier_name, suppliers.name) as supplier_name'))
            ->get()
            ->map(fn ($item) => [...(array) $item, 'photo_url' => $item->photo_path ? '/product-photo/'.basename($item->photo_path) : null])
            ->values();

        $packages = DB::table('order_packages')->where('order_id', $id)->orderBy('id')->get()->map(function ($package) {
            $contents = DB::table('order_package_items')
                ->join('order_items', 'order_items.id', '=', 'order_package_items.order_item_id')
                ->where('order_package_items.order_package_id', $package->id)
                ->orderBy('order_package_items.id')
                ->get(['order_items.name', 'order_package_items.quantity']);

            return [...(array) $package, 'items' => $contents];
        })->values();

        $order->public_tracking_url = $order->public_tracking_code ? route('public.tracking.link', $order->public_tracking_code) : null;

        return Inertia::render('Module/OrderShow', ['order' => $order, 'items' => $items, 'packages' => $packages, 'company' => config('madina.company')]);
    }

    private function showPublicRequest(int $id)
    {
        $contactRequest = DB::table('contact_requests')->find($id);
        abort_unless($contactRequest, 404);
        if ($contactRequest->status === 'nouvelle') {
            DB::table('contact_requests')->where('id', $id)->update(['status' => 'lue', 'updated_at' => now()]);
            $contactRequest->status = 'lue';
        }

        $contactRequest->reference_image_url = $contactRequest->reference_image_path ? route('contact-requests.reference-image', $id) : null;

        return Inertia::render('Module/PublicRequestShow', ['request' => $contactRequest]);
    }

    private function showShipment(int $id)
    {
        $shipment = DB::table('shipments')
            ->leftJoin('orders', 'orders.id', '=', 'shipments.order_id')
            ->leftJoin('clients', 'clients.id', '=', 'orders.client_id')
            ->leftJoin('inventory_products', 'inventory_products.id', '=', 'shipments.inventory_product_id')
            ->where('shipments.id', $id)
            ->select('shipments.*', 'orders.number as order_number', 'clients.name as client_name', 'inventory_products.name as stock_product_name', 'inventory_products.photo_path as stock_product_photo_path')
            ->first();
        abort_unless($shipment, 404);

        $products = $shipment->shipment_type === 'stock'
            ? collect([['name' => $shipment->stock_product_name, 'specifications' => null, 'quantity' => $shipment->stock_quantity, 'photo_url' => $shipment->stock_product_photo_path ? '/product-photo/'.basename($shipment->stock_product_photo_path) : null]])
            : DB::table('order_items')
                ->where('order_id', $shipment->order_id)
                ->orderBy('id')
                ->get(['name', 'specifications', 'quantity', 'photo_path'])
                ->map(fn ($item) => [...(array) $item, 'photo_url' => $item->photo_path ? '/product-photo/'.basename($item->photo_path) : null])
                ->values();

        return Inertia::render('Module/ShipmentShow', ['shipment' => $shipment, 'products' => $products]);
    }

    public function pdf(string $module, int $id)
    {
        abort_unless(in_array($module, ['devis', 'factures'], true), 404);

        if ($module === 'devis') {
            $document = DB::table('quotes')
                ->join('clients', 'clients.id', '=', 'quotes.client_id')
                ->whereNull('quotes.deleted_at')
                ->where('quotes.id', $id)
                ->select('quotes.*', 'clients.number as client_number', DB::raw('COALESCE(quotes.client_name, clients.name) as document_client_name'), 'quotes.contact as client_contact', 'clients.address as client_address')
                ->first();
            abort_unless($document, 404);
            $document->client_name = $document->document_client_name;
            $items = DB::table('quote_items')->where('quote_id', $id)->orderBy('id')->get()->map(function ($item) {
                $item->photo_data = $this->storage->dataUri($item->photo_path);

                return $item;
            });
            $title = 'DEVIS';
            $directory = 'quotes';
        } else {
            $document = DB::table('invoices')
                ->join('clients', 'clients.id', '=', 'invoices.client_id')
                ->join('orders', 'orders.id', '=', 'invoices.order_id')
                ->whereNull('invoices.deleted_at')
                ->where('invoices.id', $id)
                ->select('invoices.*', 'clients.number as client_number', 'clients.name as client_name', 'clients.contact as client_contact', 'clients.address as client_address', 'orders.number as order_number')
                ->first();
            abort_unless($document, 404);
            $products = DB::table('order_items')->where('order_id', $document->order_id)->orderBy('id')->get(['name', 'specifications', 'quantity', 'client_total']);
            if ($document->type === 'produits' && $products->isNotEmpty()) {
                $productsTotal = (float) $products->sum('client_total');
                $factor = $productsTotal > 0 ? (float) $document->subtotal / $productsTotal : 1;
                $items = $products->map(function ($product) use ($factor) {
                    $quantity = (float) $product->quantity;
                    $amount = (float) $product->client_total * $factor;

                    return (object) ['label' => $product->name, 'specifications' => $product->specifications, 'quantity' => $quantity, 'unit_price' => $quantity > 0 ? $amount / $quantity : 0, 'amount' => $amount];
                });
            } else {
                $items = collect(json_decode($document->lines ?? '[]', false) ?: []);
            }
            $title = 'FACTURE';
            $directory = 'invoices';
        }

        $logoPath = public_path('brand/madina-import-logo-transparent.png');
        $logoData = file_exists($logoPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath)) : null;
        $company = config('madina.company');
        $contents = Pdf::loadView('pdf.document', compact('module', 'document', 'items', 'title', 'logoData', 'company'))->setPaper('a4')->output();
        $filename = preg_replace('/[^A-Za-z0-9_-]+/', '-', $document->number).'.pdf';
        $path = $this->storage->putDocumentPdf($directory, $filename, $contents);

        return $this->storage->download($path, $filename);
    }

    public function paymentReceipt(int $id)
    {
        $payment = DB::table('client_payments')
            ->join('clients', 'clients.id', '=', 'client_payments.client_id')
            ->leftJoin('orders', 'orders.id', '=', 'client_payments.order_id')
            ->leftJoin('invoices', 'invoices.id', '=', 'client_payments.invoice_id')
            ->where('client_payments.id', $id)
            ->select('client_payments.*', 'clients.number as client_number', 'clients.name as client_name', 'clients.contact as client_contact', 'clients.address as client_address', 'clients.credit_balance as client_credit_balance', 'orders.number as order_number', 'invoices.number as invoice_number')
            ->first();
        abort_unless($payment, 404);

        $payment->receipt_number = 'REC-MI-'.date('Y', strtotime($payment->paid_at)).'-'.str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT);
        $payment->credit_amount = max(0, (float) $payment->amount - (float) $payment->allocated_amount);
        [$paymentReason,$paymentObject,$paymentNotes] = $this->paymentReasonAndNotes($payment->type, $payment->notes);
        $payment->type_label = $this->paymentTypeLabel($paymentReason);
        $payment->payment_object = $paymentObject;
        $payment->notes = $paymentNotes;
        $logoPath = public_path('brand/madina-import-logo-transparent.png');
        $logoData = file_exists($logoPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath)) : null;
        $company = config('madina.company');
        $contents = Pdf::loadView('pdf.payment-receipt', compact('payment', 'logoData', 'company'))->setPaper('a4')->output();
        $filename = $payment->receipt_number.'.pdf';
        $path = $this->storage->putDocumentPdf('receipts', $filename, $contents);

        return $this->storage->download($path, $filename);
    }

    public function update(StoreModuleRequest $request, string $module, int $id, BusinessCalculator $calculator, MadinaRevenueCalculator $revenueCalculator)
    {
        if ($module === 'commandes' && DB::table('orders')->where('id',$id)->whereNotNull('user_id')->exists()) {
            throw ValidationException::withMessages(['status'=>'Utilisez la gestion des paiements manuels pour traiter une commande web.']);
        }
        $config = $this->config($module);
        abort_unless($config['editable'] ?? false, 404);
        $query = DB::table($config['table']);
        if (DB::getSchemaBuilder()->hasColumn($config['table'], 'deleted_at')) {
            $query->whereNull('deleted_at');
        } $old = $query->find($id);
        abort_unless($old, 404);
        $data = $request->validated();
        DB::transaction(function () use ($request, $config, $module, $id, $old, $data, $calculator, $revenueCalculator) {
            $this->applyUpdate($module, $id, $old, $data, $request->user()->id, $calculator, $revenueCalculator);
            DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'event' => $module.'.modifie', 'auditable_type' => $config['table'], 'auditable_id' => $id, 'old_values' => $this->auditJson($old), 'new_values' => $this->auditJson($data), 'ip_address' => $request->ip(), 'created_at' => now()]);
        });

        return redirect()->route('modules.index', $module)->with('success', $config['title'].' : modifications enregistrées.');
    }

    public function destroyEmployee(Request $request, int $id)
    {
        $employee = DB::table('employees')->whereNull('deleted_at')->find($id);
        abort_unless($employee, 404);
        DB::transaction(function () use ($request, $employee, $id) {
            $leftAt = $request->input('left_at', today()->toDateString());
            $reason = $request->input('departure_reason') ?: 'Départ de l’entreprise';
            DB::table('employees')->where('id', $id)->update(['active' => false, 'left_at' => $leftAt, 'departure_reason' => $reason, 'deleted_at' => now(), 'updated_at' => now()]);
            DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'event' => 'employes.depart', 'auditable_type' => 'employees', 'auditable_id' => $id, 'old_values' => $this->auditJson($employee), 'new_values' => $this->auditJson(['active' => false, 'left_at' => $leftAt, 'departure_reason' => $reason]), 'ip_address' => $request->ip(), 'created_at' => now()]);
        });

        return redirect()->route('modules.index', 'employes')->with('success', 'Employé retiré de l’entreprise. Son historique salarial est conservé.');
    }

    public function destroy(Request $request, string $module, int $id)
    {
        abort_unless(in_array($module, ['commandes', 'factures'], true), 404);
        $config = $this->config($module);

        DB::transaction(function () use ($request, $module, $id, $config) {
            $query = DB::table($config['table'])->where('id', $id)->lockForUpdate();
            if (DB::getSchemaBuilder()->hasColumn($config['table'], 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $record = $query->first();
            abort_unless($record, 404);

            if ($module === 'factures' && DB::table('client_payments')->where('invoice_id', $id)->exists()) {
                throw ValidationException::withMessages(['delete' => 'Cette facture comporte des paiements. Supprimez ou réaffectez ces paiements avant la facture.']);
            }
            if ($module === 'commandes') {
                foreach (['invoices', 'client_payments', 'supplier_payment_allocations', 'shipments', 'expenses', 'delivery_notes', 'payment_submissions'] as $relatedTable) {
                    if (DB::table($relatedTable)->where('order_id', $id)->exists()) {
                        throw ValidationException::withMessages(['delete' => 'Cette commande possède des factures, paiements ou autres opérations liées. Supprimez ou réaffectez-les avant la commande.']);
                    }
                }
                if ($record->user_id !== null && $record->payment_status === 'confirmed') {
                    throw ValidationException::withMessages(['delete' => 'Une commande web confirmée ne peut pas être supprimée depuis cette liste.']);
                }
                $items = DB::table('order_items')->where('order_id', $id)->get();
                $this->syncOrderStock($items, $record->user_id === null && $this->orderUsesStock($record->status), [], false, $request->user()->id, $record->number);
            }
            DB::table($config['table'])->where('id', $id)->delete();
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id,
                'event' => $module.'.supprime',
                'auditable_type' => $config['table'],
                'auditable_id' => $id,
                'old_values' => $this->auditJson($record),
                'new_values' => null,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        return redirect()->route('modules.index', $module)->with('success', $config['title'].' : enregistrement supprimé.');
    }

    public function store(StoreModuleRequest $request, string $module, NumberSequenceService $numbers, BusinessCalculator $calculator, MadinaRevenueCalculator $revenueCalculator)
    {
        $data = $request->validated();
        $result = DB::transaction(function () use ($module, $data, $request, $numbers, $calculator, $revenueCalculator) {
            $now = now();
            $id = match ($module) {
                'clients' => DB::table('clients')->insertGetId([...$data, 'number' => $numbers->next('client'), 'active' => $data['active'] ?? true, 'credit_balance' => 0, 'created_at' => $now, 'updated_at' => $now]),
                'fournisseurs' => $this->createSupplier($data),
                'stock' => $this->createStock($data, $numbers, $request->user()->id),
                'demandes-devis' => DB::table('quote_requests')->insertGetId([...$data, 'quote_id' => null, 'created_at' => $now, 'updated_at' => $now]),
                'devis' => $this->createQuote($data, $numbers),
                'commandes' => $this->createOrder($data, $numbers, $request->user()->id),
                'paiements' => $this->createClientPayment($data, $numbers),
                'factures' => $this->createInvoice($data, $numbers),
                'achats' => $this->createSupplierPayment($data),
                'logistique' => DB::table('shipments')->insertGetId([...$data, 'mode' => 'maritime', 'created_at' => $now, 'updated_at' => $now]),
                'ventes' => $this->createLocalSale($data, $request->user()->id),
                'depenses' => DB::table('expenses')->insertGetId([...$data, 'source_type' => null, 'source_id' => null, 'created_at' => $now, 'updated_at' => $now]),
                'employes' => DB::table('employees')->insertGetId([...$data, 'active' => $data['active'] ?? true, 'created_at' => $now, 'updated_at' => $now]),
                'salaires' => $this->createSalary($data, $calculator),
                'fiscalite' => DB::table('tax_records')->insertGetId([...$this->annualTaxData($data, $revenueCalculator), 'created_at' => $now, 'updated_at' => $now]),
                default => abort(404),
            };
            if ($module === 'devis' && ! empty($data['quote_request_id'])) {
                DB::table('quote_requests')->where('id', $data['quote_request_id'])->update(['quote_id' => $id, 'status' => 'devis_envoye', 'updated_at' => $now]);
            }
            DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'event' => $module.'.cree', 'auditable_type' => $this->config($module)['table'], 'auditable_id' => $id, 'old_values' => null, 'new_values' => $this->auditJson($data), 'ip_address' => $request->ip(), 'created_at' => $now]);

            return $id;
        });

        return redirect()->route('modules.index', $module)->with('success', $this->config($module)['title'].' : enregistrement créé avec succès.');
    }

    private function createStock(array $data, NumberSequenceService $numbers, int $userId): int
    {
        $photo = $data['photo'] ?? null;
        $gallery = $data['gallery'] ?? [];
        $origins = $data['origin_order_ids'] ?? [];
        unset($data['photo'],$data['gallery'],$data['origin_order_ids']);
        $quantity = (int) $data['quantity'];
        $reserved = (int) ($data['reserved_quantity'] ?? 0);
        $data['slug'] = $this->uniqueProductSlug($data['slug'] ?? $data['name']);
        $reference = trim((string) ($data['reference'] ?? '')) ?: $numbers->next('product');
        $id = DB::table('inventory_products')->insertGetId([...$data, 'reserved_quantity' => $reserved, 'available_quantity' => max(0, $quantity - $reserved), 'total_purchase_cost' => $quantity * (float) $data['purchase_price'] + (float) ($data['freight'] ?? 0), 'sale_total' => $quantity * (float) $data['sale_price'], 'gallery_paths' => json_encode($this->storeGallery($gallery)), 'photo_path' => $this->storePhoto($photo), 'reference' => $reference, 'stock_value' => $quantity * (float) $data['purchase_price'], 'entered_at' => $quantity > 0 ? today() : null, 'exited_at' => null, 'created_at' => now(), 'updated_at' => now()]);
        $this->syncStockOrigins($id, $origins);
        if ($quantity > 0) {
            DB::table('stock_movements')->insert(['inventory_product_id' => $id, 'type' => 'entree', 'quantity' => $quantity, 'before_quantity' => 0, 'after_quantity' => $quantity, 'notes' => 'Stock initial', 'moved_at' => now(), 'user_id' => $userId]);
        }

        return $id;
    }

    private function updateStock(int $id, object $old, array $data, int $userId): void
    {
        $photo = $data['photo'] ?? null;
        $gallery = $data['gallery'] ?? [];
        $origins = $data['origin_order_ids'] ?? [];
        unset($data['photo'],$data['gallery'],$data['origin_order_ids']);
        $data['slug'] = $this->uniqueProductSlug($data['slug'] ?? $data['name'], $id);
        $data['reference'] = trim((string) ($data['reference'] ?? '')) ?: $old->reference;
        $before = (int) $old->quantity;
        $after = (int) $data['quantity'];
        $reserved = (int) ($data['reserved_quantity'] ?? 0);
        DB::table('inventory_products')->where('id', $id)->update([...$data, 'reserved_quantity' => $reserved, 'available_quantity' => max(0, $after - $reserved), 'total_purchase_cost' => $after * (float) $data['purchase_price'] + (float) ($data['freight'] ?? 0), 'sale_total' => $after * (float) $data['sale_price'], 'gallery_paths' => $gallery ? json_encode($this->storeGallery($gallery)) : $old->gallery_paths, 'photo_path' => $photo ? $this->storePhoto($photo) : $old->photo_path, 'stock_value' => $after * (float) $data['purchase_price'], 'entered_at' => $after > $before ? today() : $old->entered_at, 'exited_at' => $after < $before ? today() : $old->exited_at, 'updated_at' => now()]);
        $this->syncStockOrigins($id, $origins);
        if ($after !== $before) {
            DB::table('stock_movements')->insert(['inventory_product_id' => $id, 'type' => 'inventaire', 'quantity' => abs($after - $before), 'before_quantity' => $before, 'after_quantity' => $after, 'notes' => 'Correction manuelle auditée', 'moved_at' => now(), 'user_id' => $userId]);
        }
    }

    private function syncStockOrigins(int $productId, array $orderIds): void
    {
        DB::table('inventory_product_origins')->where('inventory_product_id', $productId)->delete();
        $now = now();
        foreach (array_unique($orderIds) as $orderId) {
            DB::table('inventory_product_origins')->insert(['inventory_product_id' => $productId, 'order_id' => $orderId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function updateCatalogue(int $id, object $old, array $data): void
    {
        $gallery = $data['gallery'] ?? [];
        unset($data['gallery']);
        $data['slug'] = $this->uniqueProductSlug($data['slug'] ?? $old->name, $id);
        DB::table('inventory_products')->where('id', $id)->update([...$data, 'gallery_paths' => $gallery ? json_encode($this->storeGallery($gallery)) : $old->gallery_paths, 'updated_at' => now()]);
    }

    private function createSupplier(array $data): int
    {
        $products = $data['products'] ?? [];
        $id = DB::table('suppliers')->insertGetId([...Arr::except($data, 'products'), 'active' => $data['active'] ?? true, 'created_at' => now(), 'updated_at' => now()]);
        $this->replaceSupplierProducts($id, $products);

        return $id;
    }

    private function replaceSupplierProducts(int $supplierId, array $products): void
    {
        $photos = DB::table('supplier_products')->where('supplier_id', $supplierId)->pluck('photo_path', 'id')->all();
        DB::table('supplier_products')->where('supplier_id', $supplierId)->delete();
        foreach ($products as $product) {
            $photo = $product['photo'] ?? null;
            DB::table('supplier_products')->insert([...Arr::except($product, ['id', 'photo']), 'supplier_id' => $supplierId, 'photo_path' => $photo ? $this->storePhoto($photo) : ($photos[$product['id'] ?? 0] ?? null), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function createQuote(array $data, NumberSequenceService $numbers): int
    {
        if (empty($data['client_id'])) {
            $data['client_id'] = DB::table('clients')->insertGetId(['number' => $numbers->next('client'), 'name' => $data['client_name'], 'contact' => $data['client_contact'], 'type' => $data['client_type'], 'address' => null, 'notes' => 'Créé directement depuis un devis', 'active' => true, 'credit_balance' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        $client = DB::table('clients')->find($data['client_id']);
        $supplierTotal = collect($data['items'])->sum(fn ($item) => (float) $item['supplier_price'] * (float) $item['quantity']);
        $logistics = collect($data['items'])->sum(fn ($item) => ((float) ($item['china_delivery'] ?? 0) + (float) ($item['packaging'] ?? 0) + (float) ($item['freight'] ?? 0)) * (float) $item['quantity']);
        $margin = collect($data['items'])->sum(fn ($item) => (float) ($item['margin'] ?? 0) * (float) $item['quantity']);
        $total = collect($data['items'])->sum(fn ($item) => $this->quoteItemSalePrice($item));
        $id = DB::table('quotes')->insertGetId(['number' => $numbers->next('quote'), 'client_id' => $client->id, 'client_name' => $data['client_name'], 'contact' => $data['client_contact'], 'client_type' => $client->type, 'sent_at' => $data['status'] === 'brouillon' ? null : today(), 'valid_until' => $data['valid_until'], 'shipping_mode' => $data['shipping_mode'], 'shipping_delay' => $data['shipping_delay'] ?? null, 'bank_details' => $data['bank_details'] ?? null, 'payment_terms' => $data['payment_terms'] ?? null, 'warranty' => $data['warranty'] ?? null, 'status' => $data['status'], 'supplier_estimate' => $supplierTotal, 'logistics_estimate' => $logistics, 'margin' => $margin, 'total' => $total, 'currency' => 'MGA', 'notes' => $data['notes'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        $this->insertQuoteItems($id, $data['items']);

        return $id;
    }

    private function createOrder(array $data, NumberSequenceService $numbers, int $managerId): int
    {
        if (! empty($data['new_client_name'])) {
            $data['client_id'] = DB::table('clients')->insertGetId(['number' => $numbers->next('client'), 'name' => $data['new_client_name'], 'contact' => $data['new_client_contact'], 'type' => $data['new_client_type'], 'address' => $data['new_client_address'] ?? null, 'notes' => 'Créé directement depuis une commande', 'active' => true, 'credit_balance' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        $total = collect($data['items'])->sum(fn ($item) => (float) $item['client_total']);
        $deposit = (float) ($data['deposit'] ?? 0);
        if ($deposit > $total) {
            throw ValidationException::withMessages(['deposit' => 'L’acompte ne peut pas dépasser le total client.']);
        } $supplierTotal = collect($data['items'])->sum(fn ($item) => (float) $item['supplier_price'] * (float) $item['quantity']);
        $freight = collect($data['items'])->sum(fn ($item) => (float) ($item['freight'] ?? 0));
        $margin = collect($data['items'])->sum(fn ($item) => (float) ($item['margin'] ?? 0));
        $cbm = collect($data['packages'] ?? [])->sum(fn ($package) => (float) ($package['volume_cbm'] ?? 0)) ?: collect($data['items'])->sum(fn ($item) => (float) ($item['cbm'] ?? 0));
        $commissionEnabled = (bool) ($data['commission_enabled'] ?? false);
        $commission = $commissionEnabled ? collect($data['items'])->sum(fn ($item) => (float) ($item['commission'] ?? 0)) : 0;
        $number = $numbers->next('order');
        $id = DB::table('orders')->insertGetId(['number' => $number, 'client_id' => $data['client_id'], 'quote_id' => $data['quote_id'] ?? null, 'manager_id' => $managerId, 'origin' => ! empty($data['quote_id']) ? 'devis' : 'directe', 'ordered_at' => $data['ordered_at'], 'shipping_mode' => $data['shipping_mode'] ?? null, 'cbm' => $cbm, 'freight' => $freight, 'supplier_total' => $supplierTotal, 'commission_enabled' => $commissionEnabled, 'commission_base' => $supplierTotal, 'commission_rate' => $data['commission_rate'] ?? 8, 'commission_amount' => $commission, 'margin' => $margin, 'client_total' => $total, 'deposit' => $deposit, 'balance_due' => $total - $deposit, 'status' => $data['status'], 'notes' => $data['notes'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        $itemIds = $this->insertOrderItems($id, $data['items'], $commissionEnabled, $data['status']);
        $this->insertPackages($id, $data['packages'] ?? [], $itemIds, $data['items']);
        $this->syncOrderStock([], false, $data['items'], $this->orderUsesStock($data['status']), $managerId, $number);

        return $id;
    }

    private function storePhoto(?UploadedFile $photo): ?string
    {
        return $this->storage->storeProduct($photo);
    }

    private function insertQuoteItems(int $quoteId, array $items, array $existingPhotos = []): void
    {
        foreach ($items as $item) {
            $photo = $item['photo'] ?? null;
            $existing = $existingPhotos[$item['id'] ?? 0] ?? null;
            $supplier = ! empty($item['supplier_id']) ? DB::table('suppliers')->find($item['supplier_id']) : null;
            DB::table('quote_items')->insert(['quote_id' => $quoteId, 'supplier_id' => $item['supplier_id'] ?? null, 'supplier_name' => $item['supplier_name'] ?? $supplier?->name, 'supplier_contact' => $item['supplier_contact'] ?? $supplier?->contact, 'name' => $item['name'], 'specifications' => $item['specifications'] ?? null, 'quantity' => $item['quantity'], 'source_url' => $item['source_url'] ?? null, 'photo_path' => $photo ? $this->storePhoto($photo) : $existing, 'supplier_price' => $item['supplier_price'], 'china_delivery' => $item['china_delivery'] ?? 0, 'packaging' => $item['packaging'] ?? 0, 'estimated_weight' => $item['weight'] ?? null, 'estimated_cbm' => $item['cbm'] ?? null, 'estimated_freight' => $item['freight'] ?? 0, 'margin' => $item['margin'] ?? 0, 'commission' => $item['commission'] ?? 0, 'total' => $this->quoteItemSalePrice($item), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function quoteItemSalePrice(array $item): float
    {
        return ((float) $item['supplier_price']
            + (float) ($item['china_delivery'] ?? 0)
            + (float) ($item['packaging'] ?? 0)
            + (float) ($item['freight'] ?? 0)
            + (float) ($item['margin'] ?? 0)) * (float) $item['quantity'];
    }

    private function insertOrderItems(int $orderId, array $items, bool $commissionEnabled, string $status, array $existingPhotos = []): array
    {
        $ids = [];
        foreach ($items as $item) {
            $photo = $item['photo'] ?? null;
            $quotePhoto = ! empty($item['quote_item_id']) ? DB::table('quote_items')->where('id', $item['quote_item_id'])->value('photo_path') : null;
            $existing = $existingPhotos[$item['id'] ?? 0] ?? $quotePhoto;
            $supplier = ! empty($item['supplier_id']) ? DB::table('suppliers')->find($item['supplier_id']) : null;
            $inventory = ! empty($item['inventory_product_id']) ? DB::table('inventory_products')->whereNull('deleted_at')->find($item['inventory_product_id']) : null;
            $ids[] = DB::table('order_items')->insertGetId(['order_id' => $orderId, 'inventory_product_id' => $inventory?->id, 'supplier_id' => $item['supplier_id'] ?? null, 'supplier_name' => $item['supplier_name'] ?? $supplier?->name, 'supplier_contact' => $item['supplier_contact'] ?? $supplier?->contact, 'name' => $item['name'], 'specifications' => $item['specifications'] ?? null, 'quantity' => $item['quantity'], 'source_url' => $item['source_url'] ?? null, 'photo_path' => $photo ? $this->storePhoto($photo) : ($existing ?? $inventory?->photo_path), 'supplier_price' => $item['supplier_price'], 'china_delivery' => $item['china_delivery'] ?? 0, 'packaging' => $item['packaging'] ?? 0, 'weight' => $item['weight'] ?? null, 'cbm' => $item['cbm'] ?? null, 'freight' => $item['freight'] ?? 0, 'margin' => $item['margin'] ?? 0, 'commission' => $commissionEnabled ? ($item['commission'] ?? 0) : 0, 'client_total' => $item['client_total'], 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $ids;
    }

    private function insertPackages(int $orderId, array $packages, array $itemIds, array $items): void
    {
        $allocated = [];
        $references = [];
        foreach ($packages as $packageIndex => $package) {
            $normalizedReference = mb_strtolower(trim($package['reference']));
            if (isset($references[$normalizedReference])) {
                throw ValidationException::withMessages(["packages.$packageIndex.reference" => 'Chaque colis doit avoir une référence différente.']);
            }
            $references[$normalizedReference] = true;
            $seen = [];
            $packageId = DB::table('order_packages')->insertGetId(['order_id' => $orderId, 'reference' => $package['reference'], 'billing_unit' => $package['billing_unit'], 'weight_kg' => $package['weight_kg'] ?? null, 'volume_cbm' => $package['volume_cbm'] ?? null, 'notes' => $package['notes'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($package['items'] as $lineIndex => $line) {
                $index = (int) $line['item_index'];
                if (! isset($itemIds[$index])) {
                    throw ValidationException::withMessages(["packages.$packageIndex.items.$lineIndex.item_index" => 'Produit sélectionné invalide.']);
                }
                if (isset($seen[$index])) {
                    throw ValidationException::withMessages(["packages.$packageIndex.items.$lineIndex.item_index" => 'Ce produit est déjà présent dans ce colis.']);
                }
                $seen[$index] = true;
                $allocated[$index] = ($allocated[$index] ?? 0) + (float) $line['quantity'];
                if ($allocated[$index] > (float) $items[$index]['quantity']) {
                    throw ValidationException::withMessages(["packages.$packageIndex.items.$lineIndex.quantity" => 'La quantité répartie dans les colis dépasse la quantité commandée.']);
                }
                DB::table('order_package_items')->insert(['order_package_id' => $packageId, 'order_item_id' => $itemIds[$index], 'quantity' => $line['quantity'], 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function createClientPayment(array $data, NumberSequenceService $numbers): int
    {
        if (! empty($data['new_client_name'])) {
            $data['client_id'] = DB::table('clients')->insertGetId(['number' => $numbers->next('client'), 'name' => $data['new_client_name'], 'contact' => $data['new_client_contact'], 'type' => $data['new_client_type'], 'address' => $data['new_client_address'] ?? null, 'notes' => 'Créé directement depuis un paiement', 'active' => true, 'credit_balance' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        $data = Arr::except($data, ['new_client_name', 'new_client_contact', 'new_client_type', 'new_client_address']);
        $data = $this->encodePaymentReason($data);
        $amount = (float) $data['amount'];
        $allocated = $this->paymentAllocation($data);
        $id = DB::table('client_payments')->insertGetId([...$data, 'allocated_amount' => $allocated, 'status' => 'valide', 'created_at' => now(), 'updated_at' => now()]);
        if ($amount > $allocated) {
            DB::table('clients')->where('id', $data['client_id'])->increment('credit_balance', $amount - $allocated);
        }
        if (! empty($data['order_id'])) {
            $order = DB::table('orders')->lockForUpdate()->find($data['order_id']);
            DB::table('orders')->where('id', $order->id)->update(['deposit' => (float) $order->deposit + $allocated, 'balance_due' => max(0, (float) $order->balance_due - $allocated), 'updated_at' => now()]);
        }
        if (! empty($data['invoice_id'])) {
            $invoice = DB::table('invoices')->lockForUpdate()->find($data['invoice_id']);
            $paid = (float) $invoice->paid_amount + $allocated;
            DB::table('invoices')->where('id', $invoice->id)->update(['paid_amount' => $paid, 'balance_due' => max(0, (float) $invoice->subtotal - $paid), 'status' => $paid >= (float) $invoice->subtotal ? 'payee' : 'partielle', 'updated_at' => now()]);
        }

        return $id;
    }

    private function createInvoice(array $data, NumberSequenceService $numbers): int
    {
        $order = DB::table('orders')->find($data['order_id']);
        $paid = (float) ($data['paid_amount'] ?? 0);
        $subtotal = (float) $data['subtotal'];
        if ($paid > $subtotal) {
            throw ValidationException::withMessages(['paid_amount' => 'Le montant reçu ne peut pas dépasser le total.']);
        }
        $orderItems = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get();
        $orderItemsTotal = (float) $orderItems->sum('client_total');
        $factor = $orderItemsTotal > 0 ? $subtotal / $orderItemsTotal : 1;
        $lines = $data['type'] === 'produits'
            ? $orderItems->map(function ($item) use ($factor) {
                $quantity = (float) $item->quantity;
                $amount = (float) $item->client_total * $factor;

                return ['label' => $item->name, 'quantity' => $quantity, 'unit_price' => $quantity > 0 ? $amount / $quantity : 0, 'amount' => $amount];
            })->values()->all()
            : [['label' => $data['type'] === 'achat_stock' ? 'Achat stock' : 'Frais de commande', 'quantity' => 1, 'unit_price' => $subtotal, 'amount' => $subtotal]];

        return DB::table('invoices')->insertGetId(['shipping_delay' => $data['shipping_delay'] ?? null, 'bank_details' => $data['bank_details'] ?? null, 'payment_terms' => $data['payment_terms'] ?? null, 'warranty' => $data['warranty'] ?? null, 'notes' => $data['notes'] ?? null, 'number' => $numbers->next($data['type'] === 'frais' ? 'fee_invoice' : 'invoice'), 'order_id' => $order->id, 'client_id' => $order->client_id, 'type' => $data['type'], 'status' => $paid > 0 && $paid < $subtotal ? 'partielle' : $data['status'], 'issued_at' => $data['issued_at'], 'subtotal' => $subtotal, 'paid_amount' => $paid, 'balance_due' => $subtotal - $paid, 'lines' => json_encode($lines), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function createSupplierPayment(array $data): int
    {
        $proof = $data['proof'] ?? null;
        [$destination, $orderId] = $this->supplierPurchaseTarget($data['purchase_target']);
        $items = $data['items'];
        $quantity = collect($items)->sum(fn ($item) => (float) $item['quantity']);
        $id = DB::table('supplier_payments')->insertGetId([
            ...Arr::except($data, ['purchase_target', 'items', 'proof']),
            'destination_type' => $destination,
            'quantity' => $quantity,
            'unit_price' => $items[0]['unit_price'],
            'proof_path' => $this->storePurchaseProof($proof),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->replaceSupplierPaymentItems($id, $items);
        if ($orderId) {
            DB::table('supplier_payment_allocations')->insert(['supplier_payment_id' => $id, 'order_id' => $orderId, 'amount' => $data['amount']]);
        }

        return $id;
    }

    private function supplierPurchaseTarget(string $target): array
    {
        if ($target === 'stock') {
            return ['stock', null];
        }

        return ['order', (int) str_replace('order:', '', $target)];
    }

    private function replaceSupplierPaymentItems(int $paymentId, array $items): void
    {
        DB::table('supplier_payment_items')->where('supplier_payment_id', $paymentId)->delete();
        foreach ($items as $item) {
            DB::table('supplier_payment_items')->insert([
                'supplier_payment_id' => $paymentId,
                'product_name' => $item['name'],
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'china_delivery' => $item['china_delivery'] ?? 0,
                'exchange_rate' => $item['exchange_rate'],
                'total_amount' => $item['total_amount'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function storePurchaseProof(?UploadedFile $proof): ?string
    {
        return $this->storage->storePaymentProof($proof);
    }

    private function createLocalSale(array $data, int $userId): int
    {
        $product = DB::table('inventory_products')->lockForUpdate()->find($data['inventory_product_id']);
        $quantity = (float) $data['quantity'];
        if ($quantity > (float) $product->available_quantity) {
            throw ValidationException::withMessages(['quantity' => 'Stock disponible insuffisant. Quantité disponible : '.$product->available_quantity]);
        }
        $total = $quantity * (float) $data['unit_price'];
        $paid = (float) ($data['paid_amount'] ?? 0);
        if ($paid > $total) {
            throw ValidationException::withMessages(['paid_amount' => 'Le paiement ne peut pas dépasser le total de la vente.']);
        } if ($paid < $total && empty($data['buyer_name'])) {
            throw ValidationException::withMessages(['buyer_name' => 'Le nom de l’acheteur est obligatoire pour une vente non soldée.']);
        } if ($paid < $total && empty($data['buyer_contact'])) {
            throw ValidationException::withMessages(['buyer_contact' => 'Le contact est obligatoire pour une vente non soldée.']);
        }
        $after = (float) $product->quantity - $quantity;
        DB::table('inventory_products')->where('id', $product->id)->update(['quantity' => $after, 'available_quantity' => max(0, $after - (float) $product->reserved_quantity), 'total_purchase_cost' => $after * (float) $product->purchase_price + (float) $product->freight, 'sale_total' => $after * (float) $product->sale_price, 'stock_value' => $after * (float) $product->purchase_price, 'exited_at' => today(), 'updated_at' => now()]);
        DB::table('stock_movements')->insert(['inventory_product_id' => $product->id, 'type' => 'sortie', 'quantity' => $quantity, 'before_quantity' => $product->quantity, 'after_quantity' => $after, 'notes' => 'Vente locale', 'moved_at' => now(), 'user_id' => $userId]);

        return DB::table('local_sales')->insertGetId([...$data, 'total' => $total, 'balance_due' => $total - $paid, 'status' => $paid >= $total ? 'paye' : ($paid > 0 ? 'partiel' : 'credit'), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function createSalary(array $data, BusinessCalculator $calculator): int
    {
        $calc = $calculator->salary($data['gross_salary'], $data['irsa_mode'], $data['irsa_value'] ?? 0);
        $id = DB::table('salaries')->insertGetId(['employee_id' => $data['employee_id'], 'month' => date('Y-m-01', strtotime($data['month'])), 'gross_salary' => $data['gross_salary'], 'irsa_mode' => $data['irsa_mode'], 'irsa_rate' => $data['irsa_mode'] === 'pourcentage' ? $data['irsa_value'] : null, 'irsa_amount' => $calc['irsa'], 'net_salary' => $calc['net'], 'paid_at' => $data['paid_at'] ?? null, 'status' => $data['status'], 'created_at' => now(), 'updated_at' => now()]);
        if ($data['status'] === 'paye') {
            DB::table('expenses')->insert(['category' => 'salaire', 'amount' => $calc['net'], 'spent_at' => $data['paid_at'] ?? today(), 'type' => 'business', 'description' => 'Salaire net automatique', 'order_id' => null, 'status' => 'paye', 'source_type' => 'salary', 'source_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('expenses')->insert(['category' => 'IRSA', 'amount' => $calc['irsa'], 'spent_at' => $data['paid_at'] ?? today(), 'type' => 'business', 'description' => 'IRSA automatique', 'order_id' => null, 'status' => 'paye', 'source_type' => 'salary_irsa', 'source_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function annualTaxData(array $data, MadinaRevenueCalculator $revenueCalculator): array
    {
        $year = (int) $data['fiscal_year'];

        return [
            'type' => 'impot_synthetique',
            'period' => (string) $year,
            'fiscal_year' => $year,
            'calculation_base' => 'benefice_net',
            'base_amount' => $revenueCalculator->annualProfit($year),
            'rate' => MadinaRevenueCalculator::ANNUAL_TAX_RATE,
            'calculated_amount' => $revenueCalculator->annualTax($year),
            'declared_amount' => $data['declared_amount'] ?? null,
            'due_at' => $data['due_at'] ?? null,
            'status' => $data['status'] ?? 'estimation',
        ];
    }

    private function editValues(string $module, object $record): array
    {
        $values = (array) $record;
        if ($module === 'devis') {
            $values['client_contact'] = $record->contact;
            $item = DB::table('quote_items')->where('quote_id', $record->id)->first();
            if ($item) {
                $values = [...$values, 'product_name' => $item->name, 'specifications' => $item->specifications, 'quantity' => $item->quantity, 'supplier_id' => $item->supplier_id, 'commission' => $item->commission];
            }
        }
        if ($module === 'commandes') {
            $item = DB::table('order_items')->where('order_id', $record->id)->first();
            if ($item) {
                $values = [...$values, 'product_name' => $item->name, 'specifications' => $item->specifications, 'quantity' => $item->quantity, 'supplier_id' => $item->supplier_id, 'supplier_price' => $record->supplier_total];
            }
        }
        if ($module === 'achats') {
            $orderId = DB::table('supplier_payment_allocations')->where('supplier_payment_id', $record->id)->value('order_id');
            $values['purchase_target'] = ($record->destination_type ?? 'order') === 'stock' ? 'stock' : 'order:'.$orderId;
        }
        if ($module === 'stock') {
            foreach (['quantity', 'reserved_quantity', 'available_quantity', 'alert_threshold'] as $field) {
                if ($values[$field] !== null) {
                    $values[$field] = (int) $values[$field];
                }
            }
            $values['origin_order_ids'] = DB::table('inventory_product_origins')->where('inventory_product_id', $record->id)->pluck('order_id')->map(fn ($id) => (string) $id)->all();
        }
        if ($module === 'paiements') {
            [$values['type'],$values['payment_object'],$values['notes']] = $this->paymentReasonAndNotes($record->type, $record->notes);
        }
        if ($module === 'salaires') {
            $values['irsa_value'] = $record->irsa_mode === 'pourcentage' ? $record->irsa_rate : $record->irsa_amount;
            $values['month'] = date('Y-m', strtotime($record->month));
        }

        return $values;
    }

    private function applyUpdate(string $module, int $id, object $old, array $data, int $userId, BusinessCalculator $calculator, MadinaRevenueCalculator $revenueCalculator): void
    {
        if ($module === 'fournisseurs') {
            $products = $data['products'] ?? [];
            DB::table('suppliers')->where('id', $id)->update([...Arr::except($data, 'products'), 'updated_at' => now()]);
            $this->replaceSupplierProducts($id, $products);

            return;
        }
        if (in_array($module, ['clients', 'demandes-devis', 'logistique', 'depenses', 'employes'], true)) {
            DB::table($this->config($module)['table'])->where('id', $id)->update([...$data, 'updated_at' => now()]);

            return;
        }
        if ($module === 'stock') {
            $this->updateStock($id, $old, $data, $userId);

            return;
        }
        if ($module === 'catalogue') {
            $this->updateCatalogue($id, $old, $data);

            return;
        }
        if ($module === 'devis') {
            $client = DB::table('clients')->find($data['client_id']);
            $supplierTotal = collect($data['items'])->sum(fn ($item) => (float) $item['supplier_price'] * (float) $item['quantity']);
            $logistics = collect($data['items'])->sum(fn ($item) => ((float) ($item['china_delivery'] ?? 0) + (float) ($item['packaging'] ?? 0) + (float) ($item['freight'] ?? 0)) * (float) $item['quantity']);
            $margin = collect($data['items'])->sum(fn ($item) => (float) ($item['margin'] ?? 0) * (float) $item['quantity']);
            $total = collect($data['items'])->sum(fn ($item) => $this->quoteItemSalePrice($item));
            DB::table('quotes')->where('id', $id)->update(['client_id' => $client->id, 'client_name' => $data['client_name'], 'contact' => $data['client_contact'], 'client_type' => $client->type, 'sent_at' => $data['status'] === 'brouillon' ? null : ($old->sent_at ?? today()), 'valid_until' => $data['valid_until'], 'shipping_mode' => $data['shipping_mode'], 'shipping_delay' => $data['shipping_delay'] ?? null, 'bank_details' => $data['bank_details'] ?? null, 'payment_terms' => $data['payment_terms'] ?? null, 'warranty' => $data['warranty'] ?? null, 'notes' => $data['notes'] ?? null, 'status' => $data['status'], 'supplier_estimate' => $supplierTotal, 'logistics_estimate' => $logistics, 'margin' => $margin, 'total' => $total, 'updated_at' => now()]);
            $photos = DB::table('quote_items')->where('quote_id', $id)->pluck('photo_path', 'id')->all();
            DB::table('quote_items')->where('quote_id', $id)->delete();
            $this->insertQuoteItems($id, $data['items'], $photos);

            return;
        }
        if ($module === 'commandes') {
            $total = collect($data['items'])->sum(fn ($item) => (float) $item['client_total']);
            $deposit = (float) ($data['deposit'] ?? 0);
            if ($deposit > $total) {
                throw ValidationException::withMessages(['deposit' => 'L’acompte ne peut pas dépasser le total client.']);
            } $supplierTotal = collect($data['items'])->sum(fn ($item) => (float) $item['supplier_price'] * (float) $item['quantity']);
            $freight = collect($data['items'])->sum(fn ($item) => (float) ($item['freight'] ?? 0));
            $margin = collect($data['items'])->sum(fn ($item) => (float) ($item['margin'] ?? 0));
            $cbm = collect($data['packages'] ?? [])->sum(fn ($package) => (float) ($package['volume_cbm'] ?? 0)) ?: collect($data['items'])->sum(fn ($item) => (float) ($item['cbm'] ?? 0));
            $enabled = (bool) ($data['commission_enabled'] ?? false);
            $commission = $enabled ? collect($data['items'])->sum(fn ($item) => (float) ($item['commission'] ?? 0)) : 0;
            $oldItems = DB::table('order_items')->where('order_id', $id)->get();
            $this->syncOrderStock($oldItems, $this->orderUsesStock($old->status), $data['items'], $this->orderUsesStock($data['status']), $userId, $old->number);
            DB::table('orders')->where('id', $id)->update(['client_id' => $data['client_id'], 'quote_id' => $data['quote_id'] ?? null, 'origin' => ! empty($data['quote_id']) ? 'devis' : 'directe', 'ordered_at' => $data['ordered_at'], 'shipping_mode' => $data['shipping_mode'] ?? null, 'cbm' => $cbm, 'freight' => $freight, 'supplier_total' => $supplierTotal, 'commission_enabled' => $enabled, 'commission_base' => $supplierTotal, 'commission_rate' => $data['commission_rate'] ?? 8, 'commission_amount' => $commission, 'margin' => $margin, 'client_total' => $total, 'deposit' => $deposit, 'balance_due' => $total - $deposit, 'status' => $data['status'], 'notes' => $data['notes'] ?? null, 'updated_at' => now()]);
            $photos = $oldItems->pluck('photo_path', 'id')->all();
            DB::table('order_packages')->where('order_id', $id)->delete();
            DB::table('order_items')->where('order_id', $id)->delete();
            $itemIds = $this->insertOrderItems($id, $data['items'], $enabled, $data['status'], $photos);
            $this->insertPackages($id, $data['packages'] ?? [], $itemIds, $data['items']);

            return;
        }
        if ($module === 'paiements') {
            $data = Arr::except($data, ['new_client_name', 'new_client_contact', 'new_client_type', 'new_client_address']);
            $data = $this->encodePaymentReason($data);
            $amount = (float) $data['amount'];
            $allocated = $this->paymentAllocation($data);
            $this->reversePaymentEffects($old);
            DB::table('client_payments')->where('id', $id)->update([...$data, 'allocated_amount' => $allocated, 'status' => 'valide', 'updated_at' => now()]);
            $this->applyPaymentEffects((object) [...$data, 'amount' => $amount, 'allocated_amount' => $allocated]);

            return;
        }
        if ($module === 'factures') {
            $order = DB::table('orders')->find($data['order_id']);
            $subtotal = (float) $data['subtotal'];
            $paid = (float) ($data['paid_amount'] ?? 0);
            if ($paid > $subtotal) {
                throw ValidationException::withMessages(['paid_amount' => 'Le montant reçu ne peut pas dépasser le total.']);
            } DB::table('invoices')->where('id', $id)->update(['shipping_delay' => $data['shipping_delay'] ?? null, 'bank_details' => $data['bank_details'] ?? null, 'payment_terms' => $data['payment_terms'] ?? null, 'warranty' => $data['warranty'] ?? null, 'notes' => $data['notes'] ?? null, 'order_id' => $order->id, 'client_id' => $order->client_id, 'type' => $data['type'], 'issued_at' => $data['issued_at'], 'subtotal' => $subtotal, 'paid_amount' => $paid, 'balance_due' => $subtotal - $paid, 'status' => $paid >= $subtotal ? 'payee' : ($paid > 0 ? 'partielle' : $data['status']), 'lines' => json_encode([['label' => $data['type'] === 'frais' ? 'Frais de commande' : ($data['type'] === 'achat_stock' ? 'Achat stock' : 'Produits commandés'), 'quantity' => 1, 'unit_price' => $subtotal, 'amount' => $subtotal]]), 'updated_at' => now()]);

            return;
        }
        if ($module === 'achats') {
            $proof = $data['proof'] ?? null;
            [$destination, $orderId] = $this->supplierPurchaseTarget($data['purchase_target']);
            $items = $data['items'];
            DB::table('supplier_payments')->where('id', $id)->update([
                ...Arr::except($data, ['purchase_target', 'items', 'proof']),
                'destination_type' => $destination,
                'quantity' => collect($items)->sum(fn ($item) => (float) $item['quantity']),
                'unit_price' => $items[0]['unit_price'],
                'proof_path' => $proof ? $this->storePurchaseProof($proof) : $old->proof_path,
                'updated_at' => now(),
            ]);
            $this->replaceSupplierPaymentItems($id, $items);
            DB::table('supplier_payment_allocations')->where('supplier_payment_id', $id)->delete();
            if ($orderId) {
                DB::table('supplier_payment_allocations')->insert(['supplier_payment_id' => $id, 'order_id' => $orderId, 'amount' => $data['amount']]);
            }

            return;
        }
        if ($module === 'ventes') {
            $this->updateLocalSale($id, $old, $data, $userId);

            return;
        }
        if ($module === 'salaires') {
            $calc = $calculator->salary($data['gross_salary'], $data['irsa_mode'], $data['irsa_value'] ?? 0);
            DB::table('salaries')->where('id', $id)->update(['employee_id' => $data['employee_id'], 'month' => date('Y-m-01', strtotime($data['month'])), 'gross_salary' => $data['gross_salary'], 'irsa_mode' => $data['irsa_mode'], 'irsa_rate' => $data['irsa_mode'] === 'pourcentage' ? $data['irsa_value'] : null, 'irsa_amount' => $calc['irsa'], 'net_salary' => $calc['net'], 'paid_at' => $data['paid_at'] ?? null, 'status' => $data['status'], 'updated_at' => now()]);
            DB::table('expenses')->where('source_type', 'salary')->where('source_id', $id)->update(['amount' => $calc['net'], 'spent_at' => $data['paid_at'] ?? today(), 'updated_at' => now()]);
            DB::table('expenses')->where('source_type', 'salary_irsa')->where('source_id', $id)->update(['amount' => $calc['irsa'], 'spent_at' => $data['paid_at'] ?? today(), 'updated_at' => now()]);

            return;
        }
        if ($module === 'fiscalite') {
            DB::table('tax_records')->where('id', $id)->update([...$this->annualTaxData($data, $revenueCalculator), 'updated_at' => now()]);

            return;
        }
        abort(404);
    }

    private function orderUsesStock(string $status): bool
    {
        return in_array($status, ['confirmee', 'acompte_recu', 'achat_lance', 'achat_effectue'], true);
    }

    private function syncOrderStock(iterable $oldItems, bool $oldApplied, array $newItems, bool $newApplied, int $userId, string $orderNumber): void
    {
        $quantities = function (iterable $items, bool $applied): array {
            if (! $applied) {
                return [];
            }
            $totals = [];
            foreach ($items as $item) {
                $productId = (int) data_get($item, 'inventory_product_id');
                if (! $productId) {
                    continue;
                }
                $totals[$productId] = ($totals[$productId] ?? 0) + (float) data_get($item, 'quantity', 0);
            }

            return $totals;
        };

        $before = $quantities($oldItems, $oldApplied);
        $after = $quantities($newItems, $newApplied);
        $productIds = array_unique([...array_keys($before), ...array_keys($after)]);
        sort($productIds);

        foreach ($productIds as $productId) {
            $delta = ($after[$productId] ?? 0) - ($before[$productId] ?? 0);
            if (abs($delta) < 0.000001) {
                continue;
            }
            $product = DB::table('inventory_products')->whereNull('deleted_at')->lockForUpdate()->find($productId);
            if (! $product) {
                throw ValidationException::withMessages(['items' => 'Un produit de stock sélectionné n’est plus disponible.']);
            }
            if ($delta > 0 && (float) $product->available_quantity < $delta) {
                $index = collect($newItems)->search(fn ($item) => (int) ($item['inventory_product_id'] ?? 0) === $productId);
                throw ValidationException::withMessages(["items.$index.quantity" => "Stock insuffisant pour {$product->name}. Disponible : {$product->available_quantity}."]);
            }

            $quantity = (float) $product->quantity - $delta;
            $available = max(0, $quantity - (float) $product->reserved_quantity);
            DB::table('inventory_products')->where('id', $productId)->update([
                'quantity' => $quantity,
                'available_quantity' => $available,
                'total_purchase_cost' => $quantity * (float) $product->purchase_price + (float) $product->freight,
                'sale_total' => $quantity * (float) $product->sale_price,
                'stock_value' => $quantity * (float) $product->purchase_price,
                'exited_at' => $delta > 0 ? today() : $product->exited_at,
                'updated_at' => now(),
            ]);
            DB::table('stock_movements')->insert([
                'inventory_product_id' => $productId,
                'type' => $delta > 0 ? 'sortie' : 'entree',
                'quantity' => abs($delta),
                'before_quantity' => $product->quantity,
                'after_quantity' => $quantity,
                'notes' => ($delta > 0 ? 'Commande confirmée ' : 'Restauration commande ').$orderNumber,
                'moved_at' => now(),
                'user_id' => $userId,
            ]);
        }
    }

    private function reversePaymentEffects(object $payment): void
    {
        $unallocated = max(0, (float) $payment->amount - (float) $payment->allocated_amount);
        $client = DB::table('clients')->lockForUpdate()->find($payment->client_id);
        DB::table('clients')->where('id', $client->id)->update(['credit_balance' => max(0, (float) $client->credit_balance - $unallocated), 'updated_at' => now()]);
        if ($payment->order_id) {
            $order = DB::table('orders')->lockForUpdate()->find($payment->order_id);
            DB::table('orders')->where('id', $order->id)->update(['deposit' => max(0, (float) $order->deposit - (float) $payment->allocated_amount), 'balance_due' => min((float) $order->client_total, (float) $order->balance_due + (float) $payment->allocated_amount), 'updated_at' => now()]);
        }
        if ($payment->invoice_id) {
            $invoice = DB::table('invoices')->lockForUpdate()->find($payment->invoice_id);
            $paid = max(0, (float) $invoice->paid_amount - (float) $payment->allocated_amount);
            DB::table('invoices')->where('id', $invoice->id)->update(['paid_amount' => $paid, 'balance_due' => (float) $invoice->subtotal - $paid, 'status' => $paid > 0 ? 'partielle' : 'finale', 'updated_at' => now()]);
        }
    }

    private function paymentAllocation(array $data): float
    {
        $amount = (float) $data['amount'];
        if (empty($data['order_id']) && empty($data['invoice_id'])) {
            return 0;
        }
        $allocated = (float) ($data['allocated_amount'] ?? 0);
        if ($allocated > $amount) {
            throw ValidationException::withMessages(['allocated_amount' => 'Le montant affecté ne peut pas dépasser le montant reçu.']);
        }
        if (! empty($data['order_id']) && DB::table('orders')->where('id', $data['order_id'])->value('client_id') != $data['client_id']) {
            throw ValidationException::withMessages(['order_id' => 'Cette commande n’appartient pas au client sélectionné.']);
        }
        if (! empty($data['invoice_id']) && DB::table('invoices')->where('id', $data['invoice_id'])->value('client_id') != $data['client_id']) {
            throw ValidationException::withMessages(['invoice_id' => 'Cette facture n’appartient pas au client sélectionné.']);
        }

        return $allocated;
    }

    private function paymentTypeLabel(string $type): string
    {
        return [
            'acompte_commande' => 'Acompte de commande',
            'solde_commande' => 'Solde de commande',
            'fournisseur_chine' => 'Paiement fournisseur en Chine',
            'fret_transport' => 'Frais de fret / transport',
            'frais_service' => 'Frais de service',
            'autre' => 'Autre',
            'acompte' => 'Acompte',
            'intermediaire' => 'Paiement intermédiaire',
            'solde' => 'Solde',
            'remboursement' => 'Remboursement',
        ][$type] ?? ucfirst(str_replace('_', ' ', $type));
    }

    private function encodePaymentReason(array $data): array
    {
        $reason = $data['payment_reason'] ?? $data['type'];
        $object = base64_encode(trim((string) $data['payment_object']));
        $notes = trim((string) ($data['notes'] ?? ''));
        $data['notes'] = '[motif:'.$reason."]\n[objet:".$object.']'.($notes !== '' ? "\n".$notes : '');
        unset($data['payment_reason'],$data['payment_object']);

        return $data;
    }

    private function paymentReasonAndNotes(string $type, ?string $notes): array
    {
        if (preg_match('/^\[motif:([a-z_]+)](?:\R)?/u', (string) $notes, $match)) {
            $clean = preg_replace('/^\[motif:[a-z_]+](?:\R)?/u', '', (string) $notes);
            $object = '';
            if (preg_match('/^\[objet:([A-Za-z0-9+\/=]*)](?:\R)?/u', $clean, $objectMatch)) {
                $object = (string) base64_decode($objectMatch[1], true);
                $clean = preg_replace('/^\[objet:[A-Za-z0-9+\/=]*](?:\R)?/u', '', $clean);
            }

            return [$match[1], $object, $clean];
        }

        return [[
            'acompte' => 'acompte_commande',
            'solde' => 'solde_commande',
            'intermediaire' => 'frais_service',
            'remboursement' => 'autre',
        ][$type] ?? $type, '', $notes];
    }

    private function applyPaymentEffects(object $payment): void
    {
        $unallocated = max(0, (float) $payment->amount - (float) $payment->allocated_amount);
        if ($unallocated > 0) {
            DB::table('clients')->where('id', $payment->client_id)->increment('credit_balance', $unallocated);
        }
        if ($payment->order_id) {
            $order = DB::table('orders')->lockForUpdate()->find($payment->order_id);
            DB::table('orders')->where('id', $order->id)->update(['deposit' => (float) $order->deposit + (float) $payment->allocated_amount, 'balance_due' => max(0, (float) $order->balance_due - (float) $payment->allocated_amount), 'updated_at' => now()]);
        }
        if ($payment->invoice_id) {
            $invoice = DB::table('invoices')->lockForUpdate()->find($payment->invoice_id);
            $paid = (float) $invoice->paid_amount + (float) $payment->allocated_amount;
            DB::table('invoices')->where('id', $invoice->id)->update(['paid_amount' => $paid, 'balance_due' => max(0, (float) $invoice->subtotal - $paid), 'status' => $paid >= (float) $invoice->subtotal ? 'payee' : 'partielle', 'updated_at' => now()]);
        }
    }

    private function updateLocalSale(int $id, object $old, array $data, int $userId): void
    {
        $oldProduct = DB::table('inventory_products')->lockForUpdate()->find($old->inventory_product_id);
        $restored = (float) $oldProduct->quantity + (float) $old->quantity;
        DB::table('inventory_products')->where('id', $oldProduct->id)->update(['quantity' => $restored, 'available_quantity' => max(0, $restored - (float) $oldProduct->reserved_quantity), 'total_purchase_cost' => $restored * (float) $oldProduct->purchase_price + (float) $oldProduct->freight, 'sale_total' => $restored * (float) $oldProduct->sale_price, 'stock_value' => $restored * (float) $oldProduct->purchase_price, 'updated_at' => now()]);
        $product = DB::table('inventory_products')->lockForUpdate()->find($data['inventory_product_id']);
        $quantity = (float) $data['quantity'];
        if ($quantity > (float) $product->available_quantity) {
            throw ValidationException::withMessages(['quantity' => 'Stock disponible insuffisant pour corriger cette vente.']);
        } $total = $quantity * (float) $data['unit_price'];
        $paid = (float) ($data['paid_amount'] ?? 0);
        if ($paid > $total) {
            throw ValidationException::withMessages(['paid_amount' => 'Le paiement ne peut pas dépasser le total.']);
        } if ($paid < $total && (empty($data['buyer_name']) || empty($data['buyer_contact']))) {
            throw ValidationException::withMessages(['buyer_name' => 'Nom et contact requis pour une vente non soldée.']);
        } $after = (float) $product->quantity - $quantity;
        DB::table('inventory_products')->where('id', $product->id)->update(['quantity' => $after, 'available_quantity' => max(0, $after - (float) $product->reserved_quantity), 'total_purchase_cost' => $after * (float) $product->purchase_price + (float) $product->freight, 'sale_total' => $after * (float) $product->sale_price, 'stock_value' => $after * (float) $product->purchase_price, 'exited_at' => today(), 'updated_at' => now()]);
        DB::table('local_sales')->where('id', $id)->update([...$data, 'total' => $total, 'balance_due' => $total - $paid, 'status' => $paid >= $total ? 'paye' : ($paid > 0 ? 'partiel' : 'credit'), 'updated_at' => now()]);
        DB::table('stock_movements')->insert(['inventory_product_id' => $product->id, 'type' => 'inventaire', 'quantity' => $quantity, 'before_quantity' => $product->quantity, 'after_quantity' => $after, 'notes' => 'Correction vente locale', 'moved_at' => now(), 'user_id' => $userId]);
    }

    private function decorate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $lookups = [
            'client_id' => ['clients', 'name'],
            'supplier_id' => ['suppliers', 'name'],
            'order_id' => ['orders', 'number'],
            'inventory_product_id' => ['inventory_products', 'name'],
            'employee_id' => ['employees', 'name'],
            'user_id' => ['users', 'name'],
            'assigned_to' => ['users', 'name'],
            'quote_id' => ['quotes', 'number'],
        ];
        $maps = [];
        foreach ($lookups as $key => [$table,$label]) {
            $ids = collect($rows)->pluck($key)->filter(fn ($id) => $id !== null && $id !== '')->unique()->values();
            if ($ids->isEmpty()) {
                continue;
            }
            $maps[$key] = DB::table($table)->whereIn('id', $ids)->pluck($label, 'id');
        }

        $purchaseOrders = collect();
        if (array_key_exists('destination_type', $rows[0])) {
            $purchaseOrders = DB::table('supplier_payment_allocations')
                ->join('orders', 'orders.id', '=', 'supplier_payment_allocations.order_id')
                ->whereIn('supplier_payment_id', collect($rows)->pluck('id'))
                ->pluck('orders.number', 'supplier_payment_id');
        }

        return array_map(function ($row) use ($maps, $purchaseOrders) {
            if (isset($row['quote_id'])) {
                $row['quote_record_id'] = $row['quote_id'];
            } if (isset($row['order_id'])) {
                $row['order_record_id'] = $row['order_id'];
            } foreach ($maps as $key => $map) {
                if (isset($row[$key])) {
                    $row[$key] = $map[$row[$key]] ?? $row[$key];
                }
            } if (isset($row['order_record_id'])) {
                $row['order_id'] = $row['order_record_id'].'::'.$row['order_id'];
            } if (array_key_exists('proof_path', $row)) {
                $row['proof_path'] = $row['proof_path'] ? '/purchase-proof/'.basename($row['proof_path']) : ($row['proof_url'] ?? null);
            } if (array_key_exists('destination_type', $row)) {
                $row['destination_type'] = $row['destination_type'] === 'stock' ? 'Stock' : ($purchaseOrders[$row['id']] ?? 'Commande');
            }

            return $row;
        }, $rows);
    }

    private function fields(string $module): array
    {
        $select = fn ($name, $label, $options, $required = true, $default = null) => compact('name', 'label', 'options', 'required', 'default') + ['type' => 'select'];
        $multi = fn ($name, $label, $options, $required = false, $default = []) => compact('name', 'label', 'options', 'required', 'default') + ['type' => 'multiselect'];
        $input = fn ($name, $label, $type = 'text', $required = true, $default = null) => compact('name', 'label', 'type', 'required', 'default');
        $clients = in_array($module, ['devis', 'commandes', 'paiements'], true) ? DB::table('clients')->where('active', true)->orderBy('name')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->name, 'contact' => $x->contact, 'address' => $x->address, 'type' => $x->type, 'credit_balance' => (float) $x->credit_balance])->all() : [];
        $suppliers = $module === 'achats' ? DB::table('suppliers')->where('active', true)->orderBy('name')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->name, 'contact' => $x->contact])->all() : [];
        $orders = in_array($module, ['paiements', 'factures', 'achats', 'logistique', 'depenses'], true) ? DB::table('orders')->orderByDesc('id')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->number])->all() : [];
        $quotes = $module === 'commandes' ? DB::table('quotes')->whereNull('deleted_at')->orderByDesc('id')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->number])->all() : [];
        $products = $module === 'ventes' ? DB::table('inventory_products')->whereNull('deleted_at')->where('quantity', '>', 0)->orderBy('name')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->name.' ('.$x->quantity.')'])->all() : [];
        $stockProducts = $module === 'logistique' ? DB::table('inventory_products')->whereNull('deleted_at')->orderBy('name')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->name.' — '.$x->reference])->all() : [];
        $employees = $module === 'salaires' ? DB::table('employees')->where('active', true)->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->name])->all() : [];
        $invoices = $module === 'paiements' ? DB::table('invoices')->orderByDesc('id')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->number])->all() : [];
        $users = $module === 'demandes-devis' ? DB::table('users')->orderBy('name')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->name])->all() : [];
        $originOrders = [];
        $annualTax = $module === 'fiscalite'
            ? $this->annualTaxData(['fiscal_year' => (int) date('Y')], app(MadinaRevenueCalculator::class))
            : [];
        if ($module === 'stock') {
            $sourceOrders = DB::table('orders')->whereNull('deleted_at')->orderByDesc('id')->get(['id', 'number']);
            $containers = DB::table('shipments')->whereIn('order_id', $sourceOrders->pluck('id'))->whereNotNull('container_reference')->get(['order_id', 'container_reference'])->groupBy('order_id');
            $originOrders = $sourceOrders->map(function ($order) use ($containers) {
                $references = $containers->get($order->id, collect())->pluck('container_reference')->filter()->unique()->implode(', ');

                return ['value' => $order->id, 'label' => $order->number.($references ? ' · Conteneur '.$references : '')];
            })->all();
        }
        $o = fn (array $values) => array_map(fn ($v) => ['value' => $v, 'label' => ucfirst(str_replace('_', ' ', $v))], $values);
        $today = today()->toDateString();

        return match ($module) {
            'demandes-devis' => [$input('client_name', 'Nom du client'), $input('client_contact', 'Téléphone / WhatsApp / e-mail'), $select('source', 'Source de la demande', [['value' => 'facebook', 'label' => 'Facebook'], ['value' => 'bouche_a_oreille', 'label' => 'Bouche-à-oreille'], ['value' => 'autre', 'label' => 'Autre']]), $input('destination', 'Destination', 'text', false), $input('description', 'Description du produit ou service demandé', 'textarea'), $input('quantity', 'Quantité souhaitée', 'number', true, 1), $input('budget', 'Budget indicatif (Ar)', 'number', false), $input('desired_deadline', 'Délai souhaité', 'text', false), $select('shipping_mode', 'Mode de livraison souhaité', [['value' => 'maritime', 'label' => 'Maritime'], ['value' => 'aerien', 'label' => 'Aérien'], ['value' => 'non_precise', 'label' => 'Non précisé']], true, 'non_precise'), $select('status', 'Statut du prospect', [['value' => 'nouveau', 'label' => '🆕 Nouveau'], ['value' => 'a_contacter', 'label' => '📞 À contacter'], ['value' => 'a_qualifier', 'label' => '🔎 À qualifier'], ['value' => 'qualifie', 'label' => '✅ Qualifié'], ['value' => 'devis_envoye', 'label' => '💰 Devis envoyé'], ['value' => 'en_negociation', 'label' => '🔄 En négociation'], ['value' => 'commande_confirmee', 'label' => '🟢 Commande confirmée'], ['value' => 'perdu', 'label' => '🔴 Perdu'], ['value' => 'en_attente', 'label' => '⏸️ En attente']], true, 'nouveau'), $select('sourcing_priority', 'Priorité sourcing', [['value' => 'urgent', 'label' => '🔴 Urgent'], ['value' => 'prioritaire', 'label' => '🟠 Prioritaire'], ['value' => 'normal', 'label' => '🟡 Normal'], ['value' => 'faible', 'label' => '🟢 Faible']], true, 'normal'), $input('request_date', 'Date de la demande', 'date', true, $today), $select('assigned_to', 'Assigné à', $users, false), $input('internal_note', 'Note interne', 'textarea', false)],
            'clients' => [$input('name', 'Nom ou raison sociale'), $input('contact', 'WhatsApp / téléphone'), $select('type', 'Type de client', $o(['revendeur', 'entrepreneur', 'particulier', 'hotel'])), $input('address', 'Adresse', 'text', false), $input('notes', 'Notes', 'textarea', false), $select('active', 'Statut', [['value' => 1, 'label' => 'Actif'], ['value' => 0, 'label' => 'Inactif']], true, 1)],
            'fournisseurs' => [$input('name', 'Nom du fournisseur'), $input('category', 'Catégorie', 'text', false), $input('moq', 'MOQ', 'number', false), $input('production_days', 'Délai de production (jours)', 'number', false), $input('contact', 'Contact', 'text', false), $select('quality_rating', 'Qualité', $o(['1', '2', '3', '4', '5']), true, 3), $input('notes', 'Notes', 'textarea', false)],
            'stock' => [
                $input('reference', 'Référence produit / SKU', 'text', false) + ['section' => 'Identification produit'],
                $input('name', 'Nom du produit') + ['section' => 'Identification produit'],
                $input('photo', 'Photo produit', 'file', false) + ['section' => 'Identification produit'],
                $input('quantity', 'Quantité en stock', 'number', true, 0) + ['section' => 'Identification produit', 'integer' => true],
                $input('reserved_quantity', 'Quantité réservée', 'number', false, 0) + ['section' => 'Identification produit', 'integer' => true],
                $input('available_quantity', 'Quantité disponible', 'number', false, 0) + ['section' => 'Identification produit', 'readOnly' => true, 'integer' => true],
                $input('alert_threshold', 'Seuil d’alerte', 'number', false) + ['section' => 'Identification produit', 'integer' => true],
                $input('purchase_price', 'Prix d’achat unitaire (Ar)', 'number') + ['section' => 'Coûts d’achat & transport'],
                $input('cbm', 'CBM / volume', 'number', false) + ['section' => 'Coûts d’achat & transport'],
                $input('freight', 'Fret alloué au produit (Ar)', 'number', false, 0) + ['section' => 'Coûts d’achat & transport'],
                $input('total_purchase_cost', 'Prix total achat', 'number', false, 0) + ['section' => 'Coûts d’achat & transport', 'readOnly' => true, 'money' => true],
                $input('sale_price', 'Prix de vente unitaire (Ar)', 'number') + ['section' => 'Vente'],
                $input('sale_total', 'Prix total vente', 'number', false, 0) + ['section' => 'Vente', 'readOnly' => true, 'money' => true],
                $multi('origin_order_ids', 'Commande(s) d’origine / conteneur', $originOrders) + ['section' => 'Liaison'],
            ],
            'catalogue' => [
                $input('slug', 'Adresse catalogue (générée automatiquement si vide)', 'text', false),
                $input('gallery', 'Galerie catalogue — 6 photos maximum', 'files', false),
                $input('category', 'Catégorie catalogue', 'text', false),
                $input('short_description', 'Description courte', 'textarea', false),
                $input('catalog_description', 'Description catalogue', 'textarea', false),
                $select('public_availability_status', 'Disponibilité affichée au public', [
                    ['value' => 'out_of_stock', 'label' => 'Rupture'],
                    ['value' => 'available_now', 'label' => 'Disponible de suite'],
                    ['value' => 'on_order', 'label' => 'Sur commande'],
                ], true, 'available_now'),
                $select('is_published', 'Publication catalogue', [['value' => 0, 'label' => 'Non publié'], ['value' => 1, 'label' => 'Publié']], true, 0),
                $select('is_featured', 'Mise en avant sur l’accueil', [['value' => 0, 'label' => 'Non'], ['value' => 1, 'label' => 'Oui']], true, 0),
                $select('show_price', 'Afficher le prix de vente', [['value' => 0, 'label' => 'Masquer le prix'], ['value' => 1, 'label' => 'Afficher le prix']], true, 0),
            ],
            'devis' => [$select('client_id', 'Client enregistré (optionnel)', $clients, false), $input('client_name', 'Nom du client'), $input('client_contact', 'Contact du client'), $select('client_type', 'Type de client', $o(['revendeur', 'entrepreneur', 'particulier', 'hotel']), true, 'particulier'), $input('valid_until', 'Valide jusqu’au', 'date'), $select('shipping_mode', 'Mode d’envoi', [['value' => 'maritime', 'label' => 'Maritime'], ['value' => 'aerien', 'label' => 'Aérien']]), $input('shipping_delay', 'Délai d’expédition', 'text', false), $select('status', 'Statut', [['value' => 'brouillon', 'label' => 'Brouillon'], ['value' => 'envoye', 'label' => 'Envoyé'], ['value' => 'negociation', 'label' => 'Négociation'], ['value' => 'accepte', 'label' => 'Accepté'], ['value' => 'refuse', 'label' => 'Refusé'], ['value' => 'sans_reponse', 'label' => 'Sans réponse'], ['value' => 'relance_1', 'label' => 'Relance 1'], ['value' => 'relance_2', 'label' => 'Relance 2']], true, 'brouillon'), $input('bank_details', 'Informations bancaires / compte bancaire', 'textarea', false), $input('payment_terms', 'Conditions de paiement', 'textarea', false), $input('warranty', 'Garantie', 'textarea', false), $input('notes', 'Note / remarque', 'textarea', false)],
            'commandes' => [$select('quote_id', 'Créer à partir du devis n°', $quotes, false), $select('client_id', 'Client', $clients), $select('commission_enabled', 'Appliquer une commission', [['value' => 0, 'label' => 'Non'], ['value' => 1, 'label' => 'Oui']], true, 0), $input('commission_rate', 'Taux commission (%)', 'number', false, 8), $input('deposit', 'Acompte reçu (Ar)', 'number', false, 0), $input('ordered_at', 'Date de commande', 'date', true, $today), $select('shipping_mode', 'Mode d’envoi', $o(['aerien', 'maritime']), false), $select('status', 'Statut', [['value' => 'brouillon', 'label' => 'Brouillon'], ['value' => 'demande_recue', 'label' => 'Demande reçue'], ['value' => 'attente_validation', 'label' => 'Attente validation'], ['value' => 'confirmee', 'label' => 'Confirmée'], ['value' => 'acompte_recu', 'label' => 'Acompte reçu'], ['value' => 'achat_lance', 'label' => 'Achat lancé'], ['value' => 'achat_effectue', 'label' => 'Achat effectué']], true, 'brouillon'), $input('notes', 'Notes internes', 'textarea', false)],
            'paiements' => [$select('client_id', 'Client', $clients), $select('order_id', 'Commande à créditer (optionnelle)', $orders, false), $select('invoice_id', 'Facture à créditer (optionnelle)', $invoices, false), $input('paid_at', 'Date', 'date', true, $today), $input('amount', 'Montant reçu (Ar)', 'number'), $input('allocated_amount', 'Montant affecté (Ar)', 'number', false, 0), $select('method', 'Mode de paiement', $o(['Mobile Money', 'Virement bancaire', 'Espèces', 'Chèque'])), $input('reference', 'Référence', 'text', false), $select('type', 'Motif du paiement', [['value' => 'acompte_commande', 'label' => 'Acompte de commande'], ['value' => 'solde_commande', 'label' => 'Solde de commande'], ['value' => 'fournisseur_chine', 'label' => 'Paiement fournisseur en Chine'], ['value' => 'fret_transport', 'label' => 'Frais de fret / transport'], ['value' => 'frais_service', 'label' => 'Frais de service'], ['value' => 'autre', 'label' => 'Autre']]), $input('payment_object', 'Objet du paiement', 'text'), $input('notes', 'Précision / notes (obligatoire si Autre)', 'textarea', false)],
            'factures' => [$select('order_id', 'Commande', $orders), $select('type', 'Type de facture', [['value' => 'produits', 'label' => 'Produits'], ['value' => 'frais', 'label' => 'Frais'], ['value' => 'achat_stock', 'label' => 'Achat stock']]), $input('issued_at', 'Date', 'date', true, $today), $input('subtotal', 'Total (Ar)', 'number'), $input('paid_amount', 'Acompte (Ar)', 'number', false, 0), $select('status', 'Statut', $o(['brouillon', 'provisoire', 'finale', 'payee', 'partielle']), true, 'brouillon'), $input('shipping_delay', 'Délai d’expédition', 'text', false), $input('bank_details', 'Informations bancaires / compte bancaire', 'textarea', false), $input('payment_terms', 'Conditions de paiement', 'textarea', false), $input('warranty', 'Garantie', 'textarea', false), $input('notes', 'Note / remarque', 'textarea', false)],
            'achats' => [$select('supplier_id', 'Fournisseur', $suppliers), $select('purchase_target', 'Commande concernée / destination', [['value' => 'stock', 'label' => 'Stock'], ...array_map(fn ($order) => ['value' => 'order:'.$order['value'], 'label' => $order['label']], $orders)]), $input('paid_at', 'Date', 'date', true, $today), $input('amount', 'Montant total payé (Ar)', 'number') + ['readOnly' => true, 'money' => true], $select('method', 'Mode', $o(['WeChat', 'Alipay', 'banque'])), $input('reference', 'Référence', 'text', false), $input('proof', 'Justificatif — capture (optionnelle)', 'file', false), $input('proof_url', 'Justificatif — lien (optionnel)', 'url', false), $select('status', 'Statut du paiement', $o(['paye', 'partiel', 'en_attente'])), $input('notes', 'Notes de suivi', 'textarea', false)],
            'logistique' => [
                $select('shipment_type', 'Origine de l’expédition', [['value' => 'order', 'label' => 'Commande client'], ['value' => 'stock', 'label' => 'Stock Madina']], true, 'order') + ['section' => '1. Liaison'],
                $select('order_id', 'Numéro de commande', $orders) + ['section' => '1. Liaison', 'visibleFor' => 'order'],
                $select('inventory_product_id', 'Produit Madina à envoyer', $stockProducts) + ['section' => '1. Liaison', 'visibleFor' => 'stock'],
                $input('stock_quantity', 'Quantité envoyée', 'number') + ['section' => '1. Liaison', 'visibleFor' => 'stock'],
                $select('status', 'Statut', [
                    ['value' => 'commande_lancee', 'label' => 'Commande lancée'],
                    ['value' => 'en_attente', 'label' => 'En attente de livraison'],
                    ['value' => 'arrive_en_chine', 'label' => 'Arrivé dépôt Chine'],
                    ['value' => 'expedie', 'label' => 'Expédié'],
                    ['value' => 'en_transit', 'label' => 'En transit'],
                    ['value' => 'arrive_madagascar', 'label' => 'Arrivé Madagascar'],
                    ['value' => 'remis_client', 'label' => 'Remis au client (historique)'],
                ], true, 'commande_lancee') + ['section' => '2. Statut'],
                $input('tracking', 'Tracking number', 'text', false) + ['section' => '3. Suivi'],
                $input('forwarder', 'Transitaire', 'text', false) + ['section' => '3. Suivi'],
                $input('container_reference', 'Référence conteneur', 'text', false) + ['section' => '3. Suivi'],
                $input('china_warehouse_at', 'Date d’arrivée en Chine (dépôt)', 'date', false) + ['section' => '4. Dates', 'startRow' => true],
                $input('china_departure_at', 'Date de départ (Chine)', 'date', false) + ['section' => '4. Dates'],
                $input('expected_madagascar_at', 'Arrivage prévu (Madagascar)', 'date', false) + ['section' => '4. Dates'],
                $input('arrived_madagascar_at', 'Arrivage réel (Madagascar)', 'date', false) + ['section' => '4. Dates'],
                $input('cbm', 'CBM / volume', 'number', false) + ['section' => '5. Volume'],
                $input('package_count', 'Nombre de colis', 'number', false) + ['section' => '5. Volume'],
                $input('carton_count', 'Nombre de carton', 'number', false) + ['section' => '5. Volume'],
                $input('cost', 'Frais de fret (Ar)', 'number', false, 0) + ['section' => '6. Coût'],
            ],
            'ventes' => [$select('inventory_product_id', 'Produit', $products), $input('sold_at', 'Date de vente', 'date', true, $today), $input('quantity', 'Quantité', 'number'), $input('unit_price', 'Prix unitaire (Ar)', 'number'), $input('paid_amount', 'Montant payé (Ar)', 'number', false, 0), $select('payment_method', 'Mode de paiement', $o(['Espèces', 'Mobile Money', 'Virement']), false), $input('buyer_name', 'Nom acheteur si crédit', 'text', false), $input('buyer_contact', 'Contact acheteur si crédit', 'text', false), $input('notes', 'Note', 'textarea', false)],
            'depenses' => [$select('category', 'Catégorie', [['value' => 'achat', 'label' => 'Achat'], ['value' => 'logistique', 'label' => 'Logistique'], ['value' => 'marketing', 'label' => 'Marketing'], ['value' => 'transport', 'label' => 'Transport'], ['value' => 'loyer_depot_chine', 'label' => 'Loyer dépôt en Chine'], ['value' => 'loyer_depot_madagascar', 'label' => 'Loyer dépôt à Madagascar'], ['value' => 'loyer_bureau', 'label' => 'Loyer de bureau'], ['value' => 'services_publics', 'label' => 'Eau, électricité et services'], ['value' => 'salaire', 'label' => 'Salaire'], ['value' => 'IRSA', 'label' => 'IRSA'], ['value' => 'autre', 'label' => 'Autre']]), $input('amount', 'Montant (Ar)', 'number'), $input('spent_at', 'Date', 'date', true, $today), $select('type', 'Type de dépense', [['value' => 'business', 'label' => 'Professionnelle'], ['value' => 'personnel', 'label' => 'Personnelle']]), $input('description', 'Description', 'textarea'), $select('order_id', 'Commande liée (optionnelle)', $orders, false), $select('status', 'Statut', $o(['paye', 'en_attente']), true, 'paye')],
            'employes' => [$input('name', 'Nom et prénom'), $input('position', 'Poste'), $input('monthly_salary', 'Salaire mensuel habituel (Ar)', 'number'), $select('irsa_mode', 'Mode IRSA par défaut', $o(['pourcentage', 'fixe'])), $input('irsa_value', 'Taux (%) ou montant IRSA', 'number'), $select('active', 'Statut', [['value' => 1, 'label' => 'Actif'], ['value' => 0, 'label' => 'Inactif']], true, 1), $input('left_at', 'Date de départ', 'date', false), $input('departure_reason', 'Motif du départ', 'textarea', false)],
            'salaires' => [$select('employee_id', 'Employé', $employees), $input('month', 'Mois', 'month'), $input('gross_salary', 'Salaire brut (Ar)', 'number'), $select('irsa_mode', 'Mode IRSA', $o(['pourcentage', 'fixe'])), $input('irsa_value', 'Taux (%) ou montant fixe', 'number'), $input('paid_at', 'Date de paiement', 'date', false), $select('status', 'Statut', $o(['a_payer', 'paye']))],
            'fiscalite' => [$input('fiscal_year', 'Année fiscale', 'number', true, date('Y')), $input('base_amount', 'Bénéfice annuel calculé (Ar)', 'number', false, $annualTax['base_amount']) + ['readOnly' => true], $input('rate', 'Taux annuel (%)', 'number', false, MadinaRevenueCalculator::ANNUAL_TAX_RATE) + ['readOnly' => true], $input('calculated_amount', 'Fiscalité estimée (Ar)', 'number', false, $annualTax['calculated_amount']) + ['readOnly' => true], $input('declared_amount', 'Montant déclaré (Ar)', 'number', false), $input('due_at', 'Date limite', 'date', false), $select('status', 'Statut', $o(['estimation', 'a_declarer', 'declare', 'paye']), true, 'estimation')],
            default => abort(404),
        };
    }

    private function itemFields(string $module): array
    {
        if (array_key_exists($module, $this->itemFieldsCache)) {
            return $this->itemFieldsCache[$module];
        }
        if (! in_array($module, ['devis', 'commandes', 'achats'], true)) {
            return $this->itemFieldsCache[$module] = [];
        }
        if ($module === 'achats') {
            return $this->itemFieldsCache[$module] = [
                ['name' => 'name', 'label' => 'Nom du produit / article', 'type' => 'text', 'required' => true],
                ['name' => 'quantity', 'label' => 'Quantité', 'type' => 'number', 'required' => true],
                ['name' => 'unit_price', 'label' => 'Prix unitaire (CNY)', 'type' => 'number', 'required' => true],
                ['name' => 'china_delivery', 'label' => 'Frais de livraison Chine (CNY)', 'type' => 'number', 'required' => false],
                ['name' => 'total_cny', 'label' => 'Sous-total avant conversion (CNY)', 'type' => 'number', 'required' => false, 'readOnly' => true],
                ['name' => 'exchange_rate', 'label' => 'Cours de devise (Ar / CNY)', 'type' => 'number', 'required' => true],
                ['name' => 'total_amount', 'label' => 'Montant total converti (Ar)', 'type' => 'number', 'required' => true, 'readOnly' => true, 'money' => true],
            ];
        }
        $suppliers = DB::table('suppliers')->where('active', true)->orderBy('name')->get()->map(fn ($x) => ['value' => $x->id, 'label' => $x->name, 'contact' => $x->contact])->all();
        $base = [];
        if ($module === 'commandes') {
            $stock = DB::table('inventory_products')->whereNull('deleted_at')->orderBy('name')->get()->map(fn ($product) => [
                'value' => $product->id,
                'label' => $product->name.' — stock disponible : '.(float) $product->available_quantity,
                'name' => $product->name,
                'specifications' => $product->short_description ?? null,
                'purchase_price' => (float) $product->purchase_price,
                'sale_price' => (float) $product->sale_price,
                'available_quantity' => (float) $product->available_quantity,
                'photo_url' => $product->photo_path ? '/product-photo/'.basename($product->photo_path) : null,
            ])->all();
            $base[] = ['name' => 'inventory_product_id', 'label' => 'Produit existant dans le stock (optionnel)', 'type' => 'select', 'required' => false, 'options' => $stock];
        }
        $base[] = ['name' => 'name', 'label' => 'Nom du produit / article', 'type' => 'text', 'required' => true];
        $base[] = ['name' => 'photo', 'label' => $module === 'devis' ? 'Photo du produit sur le devis' : 'Photo réelle du produit', 'type' => 'file', 'required' => false];
        $base = [...$base, ['name' => 'specifications', 'label' => 'Spécifications', 'type' => 'textarea', 'required' => false], ['name' => 'quantity', 'label' => 'Quantité', 'type' => 'number', 'required' => true], ['name' => 'supplier_id', 'label' => 'Sélectionner un fournisseur', 'type' => 'select', 'required' => false, 'options' => $suppliers], ['name' => 'supplier_name', 'label' => 'Nom du fournisseur (saisie manuelle)', 'type' => 'text', 'required' => false], ['name' => 'supplier_contact', 'label' => 'Contact fournisseur', 'type' => 'text', 'required' => false], ['name' => 'source_url', 'label' => 'Lien 1688 / Taobao', 'type' => 'url', 'required' => false], ['name' => 'supplier_price', 'label' => 'Prix fournisseur unitaire (Ar)', 'type' => 'number', 'required' => true], ['name' => 'china_delivery', 'label' => 'Livraison locale Chine (Ar)', 'type' => 'number', 'required' => false], ['name' => 'packaging', 'label' => 'Emballage (Ar)', 'type' => 'number', 'required' => false], ['name' => 'weight', 'label' => 'Poids estimé (kg)', 'type' => 'number', 'required' => false], ['name' => 'cbm', 'label' => 'CBM estimé', 'type' => 'number', 'required' => false], ['name' => 'freight', 'label' => 'Fret (Ar)', 'type' => 'number', 'required' => false], ['name' => 'margin', 'label' => 'Marge (Ar)', 'type' => 'number', 'required' => false], ['name' => 'commission', 'label' => 'Commission (Ar)', 'type' => 'number', 'required' => false]];

        return $this->itemFieldsCache[$module] = [...$base, ['name' => $module === 'devis' ? 'total' : 'client_total', 'label' => 'Prix total (Ar)', 'type' => 'number', 'required' => true, 'readOnly' => $module === 'commandes']];
    }

    private function emptyItem(string $module): array
    {
        return collect($this->itemFields($module))->mapWithKeys(fn ($field) => [$field['name'] => in_array($field['name'], ['quantity', 'exchange_rate'], true) ? 1 : (in_array($field['type'], ['number'], true) ? 0 : '')])->all();
    }

    private function existingItems(string $module, int $id): array
    {
        if ($module === 'devis') {
            return DB::table('quote_items')->where('quote_id', $id)->orderBy('id')->get()->map(fn ($item) => ['id' => $item->id, 'name' => $item->name, 'photo' => null, 'photo_url' => $item->photo_path ? '/product-photo/'.basename($item->photo_path) : null, 'specifications' => $item->specifications, 'quantity' => $item->quantity, 'supplier_id' => $item->supplier_id, 'supplier_name' => $item->supplier_name, 'supplier_contact' => $item->supplier_contact, 'source_url' => $item->source_url, 'supplier_price' => $item->supplier_price, 'china_delivery' => $item->china_delivery, 'packaging' => $item->packaging, 'weight' => $item->estimated_weight, 'cbm' => $item->estimated_cbm, 'freight' => $item->estimated_freight, 'margin' => $item->margin, 'commission' => $item->commission, 'total' => $item->total])->all();
        }
        if ($module === 'commandes') {
            return DB::table('order_items')->where('order_id', $id)->orderBy('id')->get()->map(fn ($item) => ['id' => $item->id, 'inventory_product_id' => $item->inventory_product_id, 'name' => $item->name, 'photo' => null, 'photo_url' => $item->photo_path ? '/product-photo/'.basename($item->photo_path) : null, 'specifications' => $item->specifications, 'quantity' => $item->quantity, 'supplier_id' => $item->supplier_id, 'supplier_name' => $item->supplier_name, 'supplier_contact' => $item->supplier_contact, 'source_url' => $item->source_url, 'supplier_price' => $item->supplier_price, 'china_delivery' => $item->china_delivery, 'packaging' => $item->packaging, 'weight' => $item->weight, 'cbm' => $item->cbm, 'freight' => $item->freight, 'margin' => $item->margin, 'commission' => $item->commission, 'client_total' => $item->client_total])->all();
        }
        if ($module === 'achats') {
            $items = DB::table('supplier_payment_items')->where('supplier_payment_id', $id)->orderBy('id')->get()->map(fn ($item) => ['id' => $item->id, 'name' => $item->product_name, 'quantity' => $item->quantity, 'unit_price' => $item->unit_price, 'china_delivery' => $item->china_delivery, 'total_cny' => (float) $item->quantity * (float) $item->unit_price + (float) $item->china_delivery, 'exchange_rate' => $item->exchange_rate, 'total_amount' => $item->total_amount])->all();
            if ($items) {
                return $items;
            }
            $payment = DB::table('supplier_payments')->find($id);

            return $payment ? [['name' => 'Achat fournisseur', 'quantity' => $payment->quantity, 'unit_price' => $payment->unit_price, 'china_delivery' => 0, 'total_cny' => (float) $payment->quantity * (float) $payment->unit_price, 'exchange_rate' => 1, 'total_amount' => $payment->amount]] : [];
        }

        return [];
    }

    private function existingPackages(string $module, int $id): array
    {
        if ($module !== 'commandes' || ! DB::getSchemaBuilder()->hasTable('order_packages')) {
            return [];
        }
        $itemIndexes = DB::table('order_items')->where('order_id', $id)->orderBy('id')->pluck('id')->values()->flip();
        $packages = DB::table('order_packages')->where('order_id', $id)->orderBy('id')->get();
        $packageItems = DB::table('order_package_items')->whereIn('order_package_id', $packages->pluck('id'))->orderBy('id')->get()->groupBy('order_package_id');

        return $packages->map(function ($package) use ($itemIndexes, $packageItems) {
            $items = $packageItems->get($package->id, collect())->map(fn ($line) => ['item_index' => $itemIndexes[$line->order_item_id] ?? 0, 'quantity' => $line->quantity])->all();

            return ['reference' => $package->reference, 'billing_unit' => $package->billing_unit, 'weight_kg' => $package->weight_kg, 'volume_cbm' => $package->volume_cbm, 'notes' => $package->notes, 'items' => $items];
        })->all();
    }

    private function orderProducts(string $module): array
    {
        if (! in_array($module, ['factures', 'logistique'], true)) {
            return [];
        }

        return DB::table('order_items')->orderBy('id')->get()->groupBy('order_id')->map(fn ($items) => $items->map(fn ($item) => ['name' => $item->name, 'specifications' => $item->specifications, 'quantity' => (float) $item->quantity, 'client_total' => $item->client_total, 'unit_price' => (float) $item->quantity > 0 ? (float) $item->client_total / (float) $item->quantity : 0, 'photo_url' => $item->photo_path ? '/product-photo/'.basename($item->photo_path) : null])->values()->all())->all();
    }

    private function orderTemplates(string $module): array
    {
        if (! in_array($module, ['factures', 'logistique'], true)) {
            return [];
        }
        $orders = DB::table('orders')->whereNull('deleted_at')->orderByDesc('id')->get();
        $packageStats = $module === 'logistique'
            ? DB::table('order_packages')->whereIn('order_id', $orders->pluck('id'))->select('order_id', DB::raw('sum(volume_cbm) as volume_cbm'), DB::raw('count(*) as package_count'))->groupBy('order_id')->get()->keyBy('order_id')
            : collect();

        return $orders->map(function ($order) use ($module, $packageStats) {
            if ($module === 'logistique') {
                $stats = $packageStats->get($order->id);

                return ['id' => $order->id, 'number' => $order->number, 'cbm' => (float) ($stats?->volume_cbm ?: $order->cbm), 'package_count' => (int) ($stats?->package_count ?? 0)];
            }

            return ['id' => $order->id, 'number' => $order->number, 'client_id' => $order->client_id, 'subtotal' => (float) $order->client_total, 'paid_amount' => (float) $order->deposit, 'balance_due' => (float) $order->balance_due];
        })->keyBy('id')->all();
    }

    private function invoicePrefill(string $module, int $orderId): array
    {
        if ($module !== 'factures' || ! $orderId) {
            return [];
        }
        $order = DB::table('orders')->whereNull('deleted_at')->find($orderId);
        if (! $order) {
            return [];
        }
        $paid = (float) $order->deposit;
        $total = (float) $order->client_total;

        return ['order_id' => $order->id, 'type' => 'produits', 'issued_at' => today()->toDateString(), 'subtotal' => $total, 'paid_amount' => $paid, 'status' => $paid >= $total ? 'payee' : ($paid > 0 ? 'partielle' : 'brouillon')];
    }

    private function quoteRequestPrefill(int $requestId): array
    {
        if (! $requestId) {
            return [[], null];
        }
        $request = DB::table('quote_requests')->whereNull('deleted_at')->find($requestId);
        if (! $request || $request->quote_id) {
            return [[], null];
        }

        $prefill = [
            'quote_request_id' => $request->id,
            'client_name' => $request->client_name,
            'client_contact' => $request->client_contact,
            'client_type' => 'particulier',
            'shipping_mode' => in_array($request->shipping_mode, ['maritime', 'aerien'], true) ? $request->shipping_mode : 'maritime',
            'shipping_delay' => $request->desired_deadline,
            'notes' => $request->internal_note,
        ];
        $item = [
            ...$this->emptyItem('devis'),
            'name' => Str::limit($request->description, 255, ''),
            'specifications' => $request->description,
            'quantity' => $request->quantity,
        ];

        return [$prefill, $item];
    }

    private function quoteTemplates(string $module): array
    {
        if ($module !== 'commandes') {
            return [];
        }
        $quotes = DB::table('quotes')->leftJoin('clients', 'clients.id', '=', 'quotes.client_id')->whereNull('quotes.deleted_at')->orderByDesc('quotes.id')->get(['quotes.*', 'clients.name as saved_client_name', 'clients.contact as saved_client_contact']);
        $itemsByQuote = DB::table('quote_items')->whereIn('quote_id', $quotes->pluck('id'))->orderBy('id')->get()->groupBy('quote_id');

        return $quotes->map(function ($quote) use ($itemsByQuote) {
            $items = $itemsByQuote->get($quote->id, collect())->map(function ($item) {
                $unitPrice = (float) $item->supplier_price + (float) $item->china_delivery + (float) $item->packaging + (float) $item->estimated_freight + (float) $item->margin;

                return ['quote_item_id' => $item->id, 'name' => $item->name, 'photo' => null, 'photo_url' => $item->photo_path ? '/product-photo/'.basename($item->photo_path) : null, 'specifications' => $item->specifications, 'quantity' => $item->quantity, 'supplier_id' => $item->supplier_id, 'supplier_name' => $item->supplier_name, 'supplier_contact' => $item->supplier_contact, 'source_url' => $item->source_url, 'supplier_price' => $item->supplier_price, 'china_delivery' => $item->china_delivery, 'packaging' => $item->packaging, 'weight' => $item->estimated_weight, 'cbm' => $item->estimated_cbm, 'freight' => $item->estimated_freight, 'margin' => $item->margin, 'commission' => $item->commission, 'client_total' => $unitPrice * (float) $item->quantity];
            })->all();

            return ['id' => $quote->id, 'number' => $quote->number, 'client_id' => $quote->client_id, 'client_name' => $quote->client_name ?: $quote->saved_client_name, 'client_contact' => $quote->contact ?: $quote->saved_client_contact, 'shipping_mode' => $quote->shipping_mode, 'items' => $items];
        })->keyBy('id')->all();
    }

    private function supplierProducts(string $module, int $id): ?array
    {
        if ($module !== 'fournisseurs') {
            return null;
        }

        return DB::table('supplier_products')->where('supplier_id', $id)->orderBy('id')->get()->map(fn ($product) => [...(array) $product, 'photo' => null, 'photo_url' => $product->photo_path ? '/product-photo/'.basename($product->photo_path) : null])->all();
    }

    public function export(Request $request, string $module)
    {
        $config = $this->config($module);
        abort_unless(DB::getSchemaBuilder()->hasTable($config['table']), 404);
        $activeFilters = collect($this->filterDefinitions($module))->mapWithKeys(fn ($label, $field) => [$field => $request->string('filter_'.$field)->toString()])->filter(fn ($value) => $value !== '')->all();
        $query = $this->exportQuery($config, $request->string('q')->toString(), $activeFilters);
        $rows = $this->decorate($query->get()->map(fn ($row) => (array) $row)->all());
        if ($module === 'devis') {
            $rows = array_map(fn ($row) => [...$row, 'created_at' => $this->chinaDate($row['created_at'])], $rows);
        }
        $columns = $config['columns'];
        if ($module === 'devis') {
            [$columns,$rows] = $this->quoteExportData($rows);
        }
        $contents = Excel::raw(new StyledModuleExport($module, $config['title'], $columns, $rows), ExcelFormat::XLSX);
        $filename = $module.'-'.now()->format('Y-m-d-His').'.xlsx';
        $path = $this->storage->putExport($filename, $contents);

        return $this->storage->download($path, $filename);
    }

    private function quoteExportData(array $quotes): array
    {
        $columns = ['number' => 'N° devis', 'created_at' => 'Date du devis', 'client_id' => 'Client', 'product_name' => 'Produit', 'photo_path' => 'Photo', 'quantity' => 'Quantité', 'product_total' => 'Total produit', 'valid_until' => 'Valide jusqu’au', 'status' => 'Statut'];
        $items = DB::table('quote_items')->whereIn('quote_id', array_column($quotes, 'id'))->orderBy('id')->get()->groupBy('quote_id');
        $rows = [];
        foreach ($quotes as $quote) {
            $quoteItems = $items->get($quote['id'], collect());
            if ($quoteItems->isEmpty()) {
                $quoteItems = collect([null]);
            }
            foreach ($quoteItems as $item) {
                $rows[] = [...$quote, 'product_name' => $item?->name, 'photo_path' => $item?->photo_path, 'quantity' => $item?->quantity, 'product_total' => $item?->total];
            }
        }

        return [$columns, $rows];
    }

    private function quoteDate(): string
    {
        return now(config('madina.company.timezone', 'Asia/Shanghai'))->toDateString();
    }

    private function chinaDate(string $date): string
    {
        return Carbon::parse($date, config('app.timezone'))->timezone(config('madina.company.timezone', 'Asia/Shanghai'))->toDateString();
    }

    private function exportQuery(array $config, string $search = '', array $filters = [])
    {
        $table = $config['table'];
        $query = DB::table($table);
        $chronologicalColumns = [
            'orders' => 'ordered_at',
            'invoices' => 'issued_at',
            'expenses' => 'spent_at',
        ];
        if (isset($chronologicalColumns[$table])) {
            $query->orderByDesc($table.'.'.$chronologicalColumns[$table])->orderByDesc($table.'.id');
        } else {
            $query->orderByDesc($table.'.id');
        }
        if ($table === 'users') {
            $query->whereIn('users.role', ['super_admin', 'admin', 'assistant', 'user']);
        }
        if ($table === 'orders') {
            $query->where(function ($orders) {
                $orders->whereNull('orders.user_id')->orWhere(function ($webOrders) {
                    $webOrders->where('orders.payment_status', 'confirmed')
                        ->whereIn('orders.status', ['confirmed', 'processing', 'completed']);
                });
            });
        }
        if (DB::getSchemaBuilder()->hasColumn($table, 'deleted_at')) {
            $query->whereNull($table.'.deleted_at');
        }
        if ($search !== '') {
            $query->where(function ($nested) use ($search, $table) {
                $term = '%'.$search.'%';
                $excluded = ['id', 'password', 'remember_token', 'permissions', 'photo_path', 'proof_path', 'gallery_paths', 'public_tracking_code', 'old_values', 'new_values', 'ip_address', 'deleted_at'];
                $columns = array_filter(DB::getSchemaBuilder()->getColumnListing($table), fn ($column) => ! in_array($column, $excluded, true) && ! str_ends_with($column, '_id'));
                foreach ($columns as $column) {
                    $nested->orWhere($table.'.'.$column, 'like', $term);
                }

                $relations = [
                    'client_id' => ['clients', ['number', 'name', 'contact', 'address', 'notes']],
                    'supplier_id' => ['suppliers', ['name', 'category', 'contact', 'notes']],
                    'order_id' => ['orders', ['number', 'status', 'notes']],
                    'invoice_id' => ['invoices', ['number', 'status']],
                    'inventory_product_id' => ['inventory_products', ['reference', 'name', 'category', 'short_description', 'catalog_description']],
                    'employee_id' => ['employees', ['name', 'position']],
                    'user_id' => ['users', ['name', 'email', 'role']],
                    'assigned_to' => ['users', ['name', 'email', 'role']],
                    'manager_id' => ['users', ['name', 'email', 'role']],
                    'quote_id' => ['quotes', ['number', 'client_name', 'contact', 'notes']],
                    'quote_request_id' => ['quote_requests', ['client_name', 'client_contact', 'description', 'internal_note']],
                ];
                foreach ($relations as $foreignKey => [$relatedTable,$relatedColumns]) {
                    if (! DB::getSchemaBuilder()->hasColumn($table, $foreignKey)) {
                        continue;
                    }
                    $nested->orWhereIn($table.'.'.$foreignKey, function ($relation) use ($relatedTable, $relatedColumns, $term) {
                        $relation->select('id')->from($relatedTable)->where(function ($match) use ($relatedTable, $relatedColumns, $term) {
                            foreach ($relatedColumns as $column) {
                                $match->orWhere($relatedTable.'.'.$column, 'like', $term);
                            }
                        });
                    });
                }

                $children = [
                    'quotes' => ['quote_items', 'quote_id', ['name', 'specifications', 'supplier_name', 'supplier_contact', 'source_url']],
                    'orders' => ['order_items', 'order_id', ['name', 'specifications', 'supplier_name', 'supplier_contact', 'source_url']],
                    'suppliers' => ['supplier_products', 'supplier_id', ['name', 'specifications', 'contact', 'source_url']],
                ];
                if (isset($children[$table])) {
                    [$childTable,$foreignKey,$childColumns] = $children[$table];
                    $nested->orWhereIn($table.'.id', function ($child) use ($childTable, $foreignKey, $childColumns, $term) {
                        $child->select($foreignKey)->from($childTable)->where(function ($match) use ($childTable, $childColumns, $term) {
                            foreach ($childColumns as $column) {
                                $match->orWhere($childTable.'.'.$column, 'like', $term);
                            }
                        });
                    });
                }
            });
        }
        foreach ($filters as $field => $value) {
            $query->where($table.'.'.$field, $value);
        }

        return $query;
    }

    private function filterDefinitions(string $module): array
    {
        return match ($module) {
            'clients' => ['active' => 'Statut'],
            'demandes-devis' => ['status' => 'Statut du prospect', 'sourcing_priority' => 'Priorité sourcing'],
            'devis' => ['status' => 'Statut'],
            'commandes' => ['status' => 'Statut'],
            'paiements' => ['type' => 'Type', 'status' => 'Statut'],
            'factures' => ['type' => 'Type', 'status' => 'Statut'],
            'fournisseurs' => ['active' => 'Statut'],
            'achats' => ['method' => 'Mode', 'status' => 'Statut'],
            'logistique' => ['status' => 'Statut'],
            'ventes' => ['status' => 'Statut', 'payment_method' => 'Paiement'],
            'depenses' => ['category' => 'Catégorie', 'type' => 'Type'],
            'salaires' => ['status' => 'Statut'],
            'employes' => ['active' => 'Statut'],
            'fiscalite' => ['type' => 'Type', 'status' => 'Statut'],
            'stock' => ['is_published' => 'Catalogue', 'category' => 'Catégorie'],
            'catalogue' => ['is_published' => 'Publication', 'public_availability_status' => 'Disponibilité'],
            'demandes' => ['status' => 'Statut', 'client_type' => 'Profil'],
            'rapports' => ['event' => 'Opération'],
            default => [],
        };
    }

    private function filterValueLabel(string $module, string $field, mixed $value): string
    {
        if ($field === 'is_published') {
            return (bool) $value ? 'Publié' : 'Non publié';
        }
        if ($field === 'is_featured') {
            return (bool) $value ? 'Mis en avant' : 'Non mis en avant';
        }
        if ($field === 'public_availability_status') {
            return match ($value) {
                'out_of_stock' => 'Rupture',
                'available_now' => 'Disponible de suite',
                'on_order' => 'Sur commande',
                default => (string) $value,
            };
        }
        if ($field === 'active') {
            return (bool) $value ? 'Actif' : 'Inactif';
        }
        if ($module === 'demandes-devis' && $field === 'status') {
            return [
                'nouveau' => '🆕 Nouveau',
                'a_contacter' => '📞 À contacter',
                'a_qualifier' => '🔎 À qualifier',
                'qualifie' => '✅ Qualifié',
                'devis_envoye' => '💰 Devis envoyé',
                'en_negociation' => '🔄 En négociation',
                'commande_confirmee' => '🟢 Commande confirmée',
                'perdu' => '🔴 Perdu',
                'en_attente' => '⏸️ En attente',
            ][$value] ?? ucfirst(str_replace('_', ' ', (string) $value));
        }
        if ($module === 'demandes-devis' && $field === 'sourcing_priority') {
            return [
                'urgent' => '🔴 Urgent',
                'prioritaire' => '🟠 Prioritaire',
                'normal' => '🟡 Normal',
                'faible' => '🟢 Faible',
            ][$value] ?? ucfirst(str_replace('_', ' ', (string) $value));
        }

        return ucfirst(str_replace('_', ' ', (string) $value));
    }

    private function uniqueProductSlug(string $value, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'produit';
        $slug = $base;
        $suffix = 2;
        while (DB::table('inventory_products')->where('slug', $slug)->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    private function auditJson(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalize = function (mixed $item) use (&$normalize): mixed {
            if ($item instanceof UploadedFile) {
                return [
                    'name' => $item->getClientOriginalName(),
                    'mime_type' => $item->getClientMimeType(),
                    'size' => (int) $item->getSize(),
                ];
            }
            if (is_array($item)) {
                return array_map($normalize, $item);
            }
            if (is_object($item)) {
                return array_map($normalize, get_object_vars($item));
            }
            if (is_resource($item)) {
                return '[resource]';
            }

            return $item;
        };

        return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function storeGallery(array $files): array
    {
        return collect($files)->filter(fn ($file) => $file instanceof UploadedFile)->map(fn ($file) => $this->storePhoto($file))->filter()->values()->all();
    }
}
