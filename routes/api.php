<?php

use App\Http\Controllers\Auth\LoginClientController;
use App\Http\Controllers\CacheController;
use App\Http\Controllers\ClientAddressController;
use App\Http\Controllers\ClientWholesaleController;
use App\Http\Controllers\MercadoPagoController;
use App\Http\Controllers\SaleClientController;
use App\Http\Controllers\AbandonedCartLogController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\ShippingConfigController;
use App\Http\Controllers\ShippingOptionController;
use App\Http\Controllers\ShippingZoneController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\AttributeController;
use App\Http\Controllers\TypographyController;
use App\Http\Controllers\LabelShapeController;
use App\Http\Controllers\PdfSheetSizeController;
use App\Http\Controllers\PdfSheetSizeTypeController;
use App\Http\Controllers\PliegoController;
use App\Http\Controllers\ProductPdfDesignController;
use App\Http\Controllers\CostController;
use App\Http\Controllers\SheetExportController;
use App\Http\Controllers\ConfigurationTagController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientTypeController;
use App\Http\Controllers\ProvinceController;
use App\Http\Controllers\PersonalizationColorController;
use App\Http\Controllers\PersonalizationIconController;
use App\Http\Controllers\PdfThemeController;
use App\Http\Controllers\ShippingTemplateController;
use App\Http\Controllers\TemplateCategoryController;
use App\Http\Controllers\ProductTypeController;
use App\Http\Controllers\ProductStatusController;
use App\Http\Controllers\ProductStockStatusController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\PdfDirectoryController;
use App\Http\Controllers\HomeContentController;
use App\Http\Controllers\GeneralContentController;
use App\Http\Controllers\InstructiveController;
use App\Http\Controllers\CustomerServiceController;
use App\Http\Controllers\FacebookFeedController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CadeteController;
use App\Http\Controllers\ProductClientExclusionController;
use App\Http\Controllers\ProductVariantController;
use App\Http\Controllers\StockMovementController;

// cache
Route::get('/clear-cache', [CacheController::class, 'clearCache'])->name('clearCache');
Route::get('/run', [BackupController::class, 'createBackup']);
Route::get('/clean', [BackupController::class, 'cleanOldBackups']);
Route::get('/notify-production', [BackupController::class, 'notifyProductionOrders']);
Route::get('/notify-stalled-production', [BackupController::class, 'notifyStalledProduction']);
Route::get('/process-abandoned-carts', [BackupController::class, 'processAbandonedCarts']);
// Exportación diaria de ventas a Google Sheets (cron del hosting, 1 vez por día a la mañana)
Route::get('/export-sales-sheets', [SheetExportController::class, 'cron']);

// Auth
Route::post('login', [LoginController::class, 'login']);
Route::post('forgot-password', [LoginController::class, 'forgotPassword']);
Route::middleware('jwt.auth')->post('create-admin-user', [UserController::class, 'store']);

// Facebook/Meta Catalog Feed - Public route (outside v1 prefix for clean URL)
Route::get('/meta-catalog', [FacebookFeedController::class, 'generateFeed'])->name('meta.catalog');

// Publica
Route::prefix('v1')->group(function () {

    // Auth client
    Route::post('auth/client-login', [LoginClientController::class, 'clientLogin']);
    Route::post('auth/client-forgot-password', [LoginClientController::class, 'clientForgotPassword']);
    Route::post('auth/register', [LoginClientController::class, 'register']);

    // Product
    Route::middleware('auth.client.optional')->group(function () {
        Route::get('products', [ProductController::class, 'index']);
        Route::get('products/best-sellers', [ProductController::class, 'bestSellers']);
        Route::get('products/featured', [ProductController::class, 'featured']);
        Route::get('products/{id}', [ProductController::class, 'show']);
        Route::get('products/slug/{slug}', [ProductController::class, 'slug']);
    });
    Route::post('products/consult-price', [ProductController::class, 'sendProductInquiry']);

    // Category
    Route::get('categories', [CategoryController::class, 'getPublicCategories']);

    // Province
    Route::get('provinces', [ProvinceController::class, 'index']);

    // Sale
    Route::get('sales/statuses', [SaleController::class, 'allSaleStatus']);
    Route::get('sales/payment-method', [SaleController::class, 'allPaymentMethod']);
    Route::get('sales/channel-sale', [SaleController::class, 'allChannelSale']);
    Route::get('sales/{id}', [SaleController::class, 'showRecort']);
    Route::post('sales', [SaleController::class, 'store']);
    Route::put('sales/change-status/{id}', [SaleController::class, 'changeStatus']);
    Route::post('mercadopago/create-preference', [MercadoPagoController::class, 'createPreference']);

    // Carrito abandonado (link "Ir a mi carrito" de los mails de recuperación)
    Route::get('abandoned-cart/{uid}', [AbandonedCartLogController::class, 'showByUid']);

    // Attribute
    Route::get('attributes', [AttributeController::class, 'index']);

    // Typography
    Route::get('typographies', [TypographyController::class, 'index']);

    // colors
    Route::get('colors', [PersonalizationColorController::class, 'index']);

    // icons
    Route::get('icons', [PersonalizationIconController::class, 'index']);

    // label shapes (formas/tamaños de etiqueta del editor de PDFs)
    Route::get('label-shapes', [LabelShapeController::class, 'index']);

    // product pdf designs (diseños armados desde el editor de PDFs)
    Route::get('product-pdf-designs', [ProductPdfDesignController::class, 'index']);
    Route::get('product-pdf-designs/{id}/preview', [ProductPdfDesignController::class, 'preview']);


    // Coupons
    Route::patch('coupons/validate', [CouponController::class, 'validateCoupon']);

    // Shipping options
    Route::get('shipping-options/', [ShippingOptionController::class, 'index']);       // Listar todas
    Route::get('shipping-options/{id}', [ShippingOptionController::class, 'show']);

    // Shipping zones
    Route::get('shipping-zones/', [ShippingZoneController::class, 'index']);       // Listar todas
    Route::get('shipping-zones/{id}', [ShippingZoneController::class, 'show']); 

    // Shipping config
    Route::get('shipping-config', [ShippingConfigController::class, 'index']);
    Route::get('shipping-config/{id}', [ShippingConfigController::class, 'show']);

    // Home Content
    Route::get('home-content', [HomeContentController::class, 'show']);

    // General Content
    Route::get('general-content', [GeneralContentController::class, 'show']);

    // Instructives (Web - only active)
    Route::get('instructives', [InstructiveController::class, 'getActive']);

    // Customer Services (Web - only active)
    Route::get('customer-services', [CustomerServiceController::class, 'getActive']);

    // Contact Form
    Route::post('contact', [ContactController::class, 'sendContactForm']);

    // Coupon
    Route::get('coupons', [CouponController::class, 'index']);

    Route::post('product-pdf-designs/fix-imported-icons', [ProductPdfDesignController::class, 'fixImportedIcons']);
});

// User
Route::middleware('jwt.auth')->prefix('users')->group(function () {
    Route::get('/', [UserController::class, 'index']);
    Route::get('/cadetes', [UserController::class, 'getCadetes']);
    Route::post('/', [UserController::class, 'store']);
    Route::put('/{id}', [UserController::class, 'update']);
    Route::patch('/update-profile', [UserController::class, 'updateProfile']);
    Route::patch('/update-password', [UserController::class, 'updatePassword']);
    Route::post('/update-photo', [UserController::class, 'updatePhoto']);
    Route::delete('/{id}', [UserController::class, 'delete']);
    Route::patch('/change-status/{id}', [UserController::class, 'changeStatus']);
});

// Category
Route::middleware('jwt.auth')->prefix('categories')->group(function () {
    Route::get('/', [CategoryController::class, 'index']);
    Route::post('/', [CategoryController::class, 'store']);
    Route::put('/{id}', [CategoryController::class, 'update']);
    Route::delete('/{id}', [CategoryController::class, 'delete']);
});

// Province
Route::middleware('jwt.auth')->prefix('provinces')->group(function () {
    Route::get('/', [ProvinceController::class, 'index']);
});


// Typography
Route::middleware('jwt.auth')->prefix('typographies')->group(function () {
    Route::get('/',                                    [TypographyController::class, 'index']);
    Route::get('/{id}',                               [TypographyController::class, 'show']);
    Route::post('/',                                   [TypographyController::class, 'store']);
    Route::post('/{id}',                              [TypographyController::class, 'update']);
    Route::patch('/{id}/toggle-status',               [TypographyController::class, 'toggleStatus']);
    Route::delete('/{id}',                            [TypographyController::class, 'delete']);
    // Archivos de fuente
    Route::post('/{id}/files',                        [TypographyController::class, 'uploadFiles']);
    Route::delete('/{id}/files/{fileId}',             [TypographyController::class, 'deleteFile']);
});

// Attribute
Route::middleware('jwt.auth')->prefix('attributes')->group(function () {
    Route::get('/', [AttributeController::class, 'index']);
    Route::post('/', [AttributeController::class, 'store']);
    Route::put('/{id}', [AttributeController::class, 'update']);
    Route::delete('/{id}', [AttributeController::class, 'delete']);
    // Imágenes de attribute values
    Route::post('/values/{id}/images', [AttributeController::class, 'uploadValueImages']);
    Route::delete('/values/{id}/images', [AttributeController::class, 'deleteValueImage']);
});

// Label shapes
Route::middleware('jwt.auth')->prefix('label-shapes')->group(function () {
    Route::get('/', [LabelShapeController::class, 'index']);
    Route::get('/{id}', [LabelShapeController::class, 'show']);
    Route::get('/{id}/variants/{variantId}/usage', [LabelShapeController::class, 'variantUsage']);
    Route::post('/', [LabelShapeController::class, 'store']);
    Route::post('/{id}', [LabelShapeController::class, 'update']);
    Route::patch('/{id}/toggle-status', [LabelShapeController::class, 'toggleStatus']);
    Route::delete('/{id}', [LabelShapeController::class, 'delete']);
});

// Pdf sheet sizes (tamaños de hoja del editor de PDFs — ver PDF_TAMANOS_DE_HOJA.md)
Route::middleware('jwt.auth')->prefix('pdf-sheet-sizes')->group(function () {
    Route::get('/', [PdfSheetSizeController::class, 'index']);
    Route::get('/{id}', [PdfSheetSizeController::class, 'show']);
    Route::post('/', [PdfSheetSizeController::class, 'store']);
    Route::post('/{id}', [PdfSheetSizeController::class, 'update']);
    Route::patch('/{id}/toggle-status', [PdfSheetSizeController::class, 'toggleStatus']);
    Route::delete('/{id}', [PdfSheetSizeController::class, 'delete']);
});

// Pdf sheet size types (catálogo de "Página"/"Pliego"/... — ver PDF_TAMANOS_DE_HOJA.md)
Route::middleware('jwt.auth')->prefix('pdf-sheet-size-types')->group(function () {
    Route::get('/', [PdfSheetSizeTypeController::class, 'index']);
    Route::post('/', [PdfSheetSizeTypeController::class, 'store']);
    Route::post('/{id}', [PdfSheetSizeTypeController::class, 'update']);
    Route::delete('/{id}', [PdfSheetSizeTypeController::class, 'delete']);
});

// Pliegos (planchas de imprenta armadas con las hojas de las ventas — ver PLIEGOS.md)
Route::middleware('jwt.auth')->prefix('pliegos')->group(function () {
    Route::get('/', [PliegoController::class, 'index']);
    // Antes de "/{id}" para que no matcheen como id.
    Route::get('/available-sheets', [PliegoController::class, 'availableSheets']);
    Route::post('/download', [PliegoController::class, 'downloadMany']);
    Route::get('/sheet-cut-lines', [PliegoController::class, 'sheetCutLines']);
    Route::get('/design-cut-lines', [PliegoController::class, 'designCutLines']);
    Route::get('/{id}', [PliegoController::class, 'show']);
    Route::post('/', [PliegoController::class, 'store']);
    Route::post('/{id}', [PliegoController::class, 'update']);
    Route::get('/{id}/involved-sales', [PliegoController::class, 'involvedSales']);
    Route::post('/{id}/finalize', [PliegoController::class, 'finalize']);
    Route::post('/{id}/reopen', [PliegoController::class, 'reopen']);
    Route::get('/{id}/download', [PliegoController::class, 'download']);
    Route::get('/{id}/cut-lines', [PliegoController::class, 'cutLines']);
    Route::delete('/{id}', [PliegoController::class, 'delete']);
});

// Product Pdf Designs (editor de PDFs)
Route::middleware('jwt.auth')->prefix('product-pdf-designs')->group(function () {
    Route::get('/', [ProductPdfDesignController::class, 'index']);
    Route::get('/{id}', [ProductPdfDesignController::class, 'show']);
    Route::post('/', [ProductPdfDesignController::class, 'store']);
    // Antes de "/{id}" — si no, "import-from-pdf" matchearía como si fuera un id.
    Route::post('/import-from-pdf', [ProductPdfDesignController::class, 'importFromPdf']);
    Route::post('/import-from-product', [ProductPdfDesignController::class, 'importFromProduct']);
    Route::post('/{id}/reimport-from-product', [ProductPdfDesignController::class, 'reimportFromProduct']);
    // Pasar un diseño entre entornos (dev → prod): ver PDF_EXPORTAR_IMPORTAR_DISENO.md.
    Route::post('/import', [ProductPdfDesignController::class, 'import']);
    Route::get('/{id}/export', [ProductPdfDesignController::class, 'export']);
    Route::get('/{id}/template-usage', [ProductPdfDesignController::class, 'templateUsage']);
    Route::post('/{id}', [ProductPdfDesignController::class, 'update']);
    Route::patch('/{id}/toggle-status', [ProductPdfDesignController::class, 'toggleStatus']);
    Route::delete('/{id}', [ProductPdfDesignController::class, 'delete']);
    Route::get('/{id}/preview', [ProductPdfDesignController::class, 'preview']);
    Route::post('/{id}/background-image', [ProductPdfDesignController::class, 'uploadBackgroundImage']);
    Route::post('/{id}/element-image', [ProductPdfDesignController::class, 'uploadElementImage']);
    Route::post('/{id}/products', [ProductPdfDesignController::class, 'attachProduct']);
    // Las rutas "bulk"/"bulk-many" van antes de "/{linkId}" para que no se matcheen como si fueran un linkId.
    Route::post('/{id}/products/bulk', [ProductPdfDesignController::class, 'bulkAttachProducts']);
    Route::delete('/{id}/products/bulk', [ProductPdfDesignController::class, 'bulkDetachProducts']);
    Route::post('/{id}/products/bulk-many', [ProductPdfDesignController::class, 'bulkAttachMany']);
    Route::delete('/{id}/products/bulk-many', [ProductPdfDesignController::class, 'bulkDetachMany']);
    Route::delete('/{id}/products/{linkId}', [ProductPdfDesignController::class, 'detachProduct']);
});

// Google Sheets (exportación de ventas)
Route::middleware('jwt.auth')->prefix('sheet-exports')->group(function () {
    Route::get('/service-account', [SheetExportController::class, 'serviceAccount']);
    Route::post('/run', [SheetExportController::class, 'run']);
    Route::get('/logs', [SheetExportController::class, 'logs']);

    Route::get('/destinations', [SheetExportController::class, 'indexDestinations']);
    Route::post('/destinations', [SheetExportController::class, 'storeDestination']);
    Route::get('/destinations/{id}', [SheetExportController::class, 'showDestination']);
    Route::put('/destinations/{id}', [SheetExportController::class, 'updateDestination']);
    Route::delete('/destinations/{id}', [SheetExportController::class, 'deleteDestination']);
    Route::post('/destinations/{id}/test', [SheetExportController::class, 'testDestination']);

    Route::get('/products/{productId}', [SheetExportController::class, 'showProductConfig']);
    Route::put('/products/{productId}', [SheetExportController::class, 'updateProductConfig']);
});

// Cost
Route::middleware('jwt.auth')->prefix('costs')->group(function () {
    Route::get('/', [CostController::class, 'index']);
    Route::get('/{id}', [CostController::class, 'show']);
    Route::get('/{id}/products-preview', [CostController::class, 'productsPreview']);
    Route::post('/{id}/apply', [CostController::class, 'apply']);
    Route::post('/', [CostController::class, 'store']);
    Route::put('/{id}', [CostController::class, 'update']);
    Route::delete('/{id}', [CostController::class, 'delete']);

});

// ConfigurationTag
Route::middleware('jwt.auth')->prefix('tags')->group(function () {
    Route::get('/', [ConfigurationTagController::class, 'index']);
    Route::post('/', [ConfigurationTagController::class, 'store']);
    Route::put('/{id}', [ConfigurationTagController::class, 'update']);
    Route::delete('/{id}', [ConfigurationTagController::class, 'delete']);
});

// Profile
Route::middleware('jwt.auth')->prefix('profiles')->group(function () {
    Route::get('/', [ProfileController::class, 'index']);
    Route::post('/', [ProfileController::class, 'store']);
    Route::put('/{id}', [ProfileController::class, 'update']);
});

// Client
Route::get('clients/export/wholesale', [ClientController::class, 'exportWholesaleClients']);
Route::middleware('jwt.auth')->prefix('clients')->group(function () {
    Route::get('/', [ClientController::class, 'index']);
    
    Route::get('/{id}', [ClientController::class, 'show']);
    Route::post('/', [ClientController::class, 'store']);
    Route::put('/{id}', [ClientController::class, 'update']);
    Route::delete('/{id}', [ClientController::class, 'delete']);
});

// ClientType
Route::middleware('jwt.auth')->prefix('client-types')->group(function () {
    Route::get('/', [ClientTypeController::class, 'index']);
});

// PersonalizationColor
Route::middleware('jwt.auth')->prefix('colors')->group(function () {
    Route::get('/', [PersonalizationColorController::class, 'index']);
    Route::post('/', [PersonalizationColorController::class, 'store']);
    Route::put('/{id}', [PersonalizationColorController::class, 'update']);
    Route::delete('/{id}', [PersonalizationColorController::class, 'delete']);
});

// PersonalizationIcon
Route::middleware('jwt.auth')->prefix('icons')->group(function () {
    Route::get('/', [PersonalizationIconController::class, 'index']);
    Route::post('/', [PersonalizationIconController::class, 'store']);
    Route::put('/{id}', [PersonalizationIconController::class, 'update']);
    Route::delete('/{id}', [PersonalizationIconController::class, 'delete']);
});

// PdfTheme
Route::middleware('jwt.auth')->prefix('pdf-themes')->group(function () {
    Route::get('/', [PdfThemeController::class, 'index']);
    Route::post('/', [PdfThemeController::class, 'store']);
    Route::put('/{id}', [PdfThemeController::class, 'update']);
    Route::delete('/{id}', [PdfThemeController::class, 'delete']);
    Route::get('/suggest', [PdfThemeController::class, 'suggestForProduct']);
});

// ShippingTemplate
Route::middleware('jwt.auth')->prefix('shipping-templates')->group(function () {
    Route::get('/', [ShippingTemplateController::class, 'index']);
    Route::post('/', [ShippingTemplateController::class, 'store']);
    Route::put('/{id}', [ShippingTemplateController::class, 'update']);
    Route::delete('/{id}', [ShippingTemplateController::class, 'delete']);
});

// TemplateCategory
Route::middleware('jwt.auth')->prefix('template-categories')->group(function () {
    Route::get('/', [TemplateCategoryController::class, 'index']);
});

// ProductType
Route::middleware('jwt.auth')->prefix('product-types')->group(function () {
    Route::get('/', [ProductTypeController::class, 'index']);
});

// ProductStatus
Route::middleware('jwt.auth')->prefix('product-statuses')->group(function () {
    Route::get('/', [ProductStatusController::class, 'index']);
});

// ProductStockStatus
Route::middleware('jwt.auth')->prefix('product-stock-statuses')->group(function () {
    Route::get('/', [ProductStockStatusController::class, 'index']);
});

// Product
Route::middleware('jwt.auth')->prefix('products')->group(function () {
    Route::get('/', [ProductController::class, 'index']);
    Route::get('/{id}', [ProductController::class, 'show']);
    Route::post('/bulk-assign-categories', [ProductController::class, 'bulkAssignCategories']);
    Route::post('/apply-text-template', [ProductController::class, 'applyTextTemplate']);
    Route::delete('/bulk-delete', [ProductController::class, 'bulkDelete']);
    Route::post('/', [ProductController::class, 'store']);
    Route::post('/{id}', [ProductController::class, 'update']);
    Route::delete('/{id}', [ProductController::class, 'delete']);
    // Exclusiones mayoristas por cliente
    Route::get('/{id}/exclusions', [ProductClientExclusionController::class, 'index']);
    Route::post('/{id}/exclusions', [ProductClientExclusionController::class, 'store']);
    Route::delete('/{id}/exclusions', [ProductClientExclusionController::class, 'destroy']);
    // Bulk actions sobre variantes
    Route::post('/{id}/variants/bulk-delete',       [ProductVariantController::class, 'bulkDelete']);
    Route::post('/{id}/variants/bulk-update-price', [ProductVariantController::class, 'bulkUpdatePrice']);
    Route::post('/{id}/variants/bulk-update-stock', [ProductVariantController::class, 'bulkUpdateStock']);
    // Reordenar galería de imágenes
    Route::put('/{id}/images/positions', [ProductController::class, 'updateImagePositions']);
    // Override de imágenes de attribute value a nivel producto
    Route::post('/{productId}/attribute-values/{attributeValueId}/override-images', [ProductController::class, 'uploadAttributeValueOverrideImages']);
});

// Coupon 
Route::middleware('jwt.auth')->prefix('coupons')->group(function () {
    Route::get('/', [CouponController::class, 'index']);
    Route::get('/{id}/metrics', [CouponController::class, 'metrics']);
    Route::get('/{id}', [CouponController::class, 'show']);
    Route::post('/', [CouponController::class, 'store']);
    Route::put('/{id}', [CouponController::class, 'update']);
    Route::delete('/{id}', [CouponController::class, 'delete']);
});

// Sales
Route::middleware('jwt.auth')->prefix('sales')->group(function () {
    Route::get('/', [SaleController::class, 'index']);
    Route::get('/dashboard-stats', [SaleController::class, 'getDashboardStats']);
    Route::get('/export', [SaleController::class, 'exportExcel']);
    Route::get('/export/wholesale', [SaleController::class, 'exportWholesaleExcel']);
    Route::get('/export/clients', [SaleController::class, 'exportSalesWithClients']);
    Route::get('/{id}', [SaleController::class, 'show']);
    Route::put('/assign-user-sale-multiple', [SaleController::class, 'assignUserToMultipleSales']);
    Route::put('/assign-cadete/{id}', [SaleController::class, 'assignCadete']);
    Route::put('/assign-cadete-multiple', [SaleController::class, 'assignCadeteMultiple']);
    Route::put('/receiver-data/{id}', [SaleController::class, 'updateReceiverData']);
    Route::put('/{id}', [SaleController::class, 'update']);
    Route::put('/change-status-admin/{id}', [SaleController::class, 'changeStatusAdmin']);
    Route::put('/internal_comments/{id}', [SaleController::class, 'updateInternalComment']);
    Route::put('/customer_notes/{id}', [SaleController::class, 'updateCustomerNotes']);
    Route::put('/client-data/{id}', [SaleController::class, 'updateClientData']);
    Route::put('/update-client/{id}', [SaleController::class, 'updateSaleClient']);
    Route::put('/assign-user/{id}', [SaleController::class, 'assignUser']);
    Route::put('/associate/{id}', [SaleController::class, 'associateSale']);
    Route::put('/remove-association/{id}', [SaleController::class, 'removeAssociation']);
    Route::post('/local', [SaleController::class, 'storeLocalSale']);
    Route::put('/local/{id}', [SaleController::class, 'updateLocalSale']);
    Route::get('/generate-pdf/{id}', [SaleController::class, 'generarPdfSale']);
    Route::post('/generate-bulk-pdfs', [SaleController::class, 'generateBulkPdfs']);
    Route::get('/abandoned-cart-logs', [AbandonedCartLogController::class, 'index']);
});

// Cadete
Route::middleware('jwt.auth')->prefix('cadete')->group(function () {
    Route::post('/deliver/{saleId}', [CadeteController::class, 'markAsDelivered']);
});

// Sales Client

// Shipping options
Route::middleware('jwt.auth')->prefix('shipping-options')->group(function () {
    Route::get('/', [ShippingOptionController::class, 'index']);       // Listar todas
    Route::get('/{id}', [ShippingOptionController::class, 'show']);   // Ver una
    Route::post('/', [ShippingOptionController::class, 'store']);     // Crear
    Route::put('/{id}', [ShippingOptionController::class, 'update']); // Actualizar
    Route::delete('/{id}', [ShippingOptionController::class, 'destroy']); // Soft delete
    Route::patch('/{id}/toggle-status', [ShippingOptionController::class, 'toggleStatus']); // Activar/Desactivar
});

// Shipping zones
Route::middleware('jwt.auth')->prefix('shipping-zones')->group(function () {
    Route::get('/', [ShippingZoneController::class, 'index']);       // Listar todas
    Route::get('/{id}', [ShippingZoneController::class, 'show']);   // Ver una
    Route::post('/', [ShippingZoneController::class, 'store']);     // Crear
    Route::put('/{id}', [ShippingZoneController::class, 'update']); // Actualizar
    Route::delete('/{id}', [ShippingZoneController::class, 'destroy']); // Soft delete
    Route::patch('/{id}/toggle-status', [ShippingZoneController::class, 'toggleStatus']); // Activar/Desactivar
});

// Shipping config
Route::middleware('jwt.auth')->prefix('shipping-config')->group(function () {
    Route::put('/{id}', [ShippingConfigController::class, 'update']);
});

// PDF Directories - Admin de directorios de PDF
Route::middleware('jwt.auth')->prefix('pdf-directories')->group(function () {
    Route::get('/', [PdfDirectoryController::class, 'index']);                          // GET ALL - Listado de carpetas
    Route::get('/{fecha}', [PdfDirectoryController::class, 'getPdfsByDate']);           // GET ALL PDF de una fecha
    Route::get('/{fecha}/download-zip', [PdfDirectoryController::class, 'downloadCarpetaZip']); // Descargar carpeta en ZIP
    Route::get('/{fecha}/download/{nombrePdf}', [PdfDirectoryController::class, 'downloadPdf']); // Descargar PDF individual
    Route::get('/{fecha}/view/{nombrePdf}', [PdfDirectoryController::class, 'viewPdf']); // Ver PDF individual (vista previa, sin forzar descarga)
    Route::post('/{fecha}/regenerate/{nombrePdf}', [PdfDirectoryController::class, 'regeneratePdf']); // Regenerar un PDF puntual
});

// Home Content - Gestión de contenido de la home
Route::middleware('jwt.auth')->prefix('home-content')->group(function () {
    Route::get('/', [HomeContentController::class, 'show']);       // Ver contenido
    Route::post('/', [HomeContentController::class, 'store']);     // Crear contenido (solo una vez)
    Route::post('/update', [HomeContentController::class, 'update']); // Actualizar contenido (POST porque procesa archivos)
});

// General Content - Gestión de contenido general
Route::middleware('jwt.auth')->prefix('general-content')->group(function () {
    Route::get('/', [GeneralContentController::class, 'show']);
    Route::post('/', [GeneralContentController::class, 'store']);     // Crear contenido (solo una vez)
    Route::put('/', [GeneralContentController::class, 'update']);     // Actualizar contenido
});

// Instructives - Gestión de instructivos (Admin)
Route::middleware('jwt.auth')->prefix('instructives')->group(function () {
    Route::get('/', [InstructiveController::class, 'index']);                  // GET ALL con filtros y paginación
    Route::post('/', [InstructiveController::class, 'store']);                 // Crear instructive
    Route::put('/update-positions', [InstructiveController::class, 'updatePositions']); // Actualizar posiciones (drag & drop)
    Route::put('/{id}', [InstructiveController::class, 'update']);             // Actualizar instructive
    Route::put('/{id}/change-status', [InstructiveController::class, 'changeStatus']);  // Cambiar estado
    Route::delete('/{id}', [InstructiveController::class, 'delete']);          // Eliminar (soft delete)
});

// Customer Services (Admin)
Route::middleware('jwt.auth')->prefix('customer-services')->group(function () {
    Route::get('/', [CustomerServiceController::class, 'index']);                  // GET ALL con filtros y paginación
    Route::post('/', [CustomerServiceController::class, 'store']);                 // Crear customer service
    Route::post('/{id}', [CustomerServiceController::class, 'update']);            // Actualizar customer service (POST para files)
    Route::put('/{id}/change-status', [CustomerServiceController::class, 'changeStatus']);  // Cambiar estado
    Route::delete('/{id}', [CustomerServiceController::class, 'delete']);          // Eliminar (soft delete)
});

// Webhook de Mercado Pago (sin autenticación, MP envía notificaciones POST)
Route::match(['GET', 'POST'], '/mercadopago/webhook', [MercadoPagoController::class, 'webhook'])
    ->name('mercadopago.webhook');

Route::get('/mercadopago/success', [MercadoPagoController::class, 'success'])->name('mercadopago.success');
Route::get('/mercadopago/failure', [MercadoPagoController::class, 'failure'])->name('mercadopago.failure');
Route::get('/mercadopago/pending', [MercadoPagoController::class, 'pending'])->name('mercadopago.pending');

// client
Route::middleware('auth:client')->prefix('web')->group(function () {
    // profile
    Route::put('/profile', [ClientController::class, 'updateProfile']);

    // Sale client
    Route::get('/sales-client/history', [SaleClientController::class, 'orderHistory']);
    Route::post('/sales-client/note', [SaleClientController::class, 'requestOrderModification']);
    Route::post('/sales-client/change-address', [SaleClientController::class, 'requestAddressChange']);
    Route::post('/sales-client/claim', [SaleClientController::class, 'requestShippingClaim']);

    // Address client
    Route::get('addresses', [ClientAddressController::class, 'index']);
    Route::post('addresses', [ClientAddressController::class, 'store']);
    Route::put('addresses/{id}', [ClientAddressController::class, 'update']);

    // wholesales client
    Route::get('wholesales', [ClientWholesaleController::class, 'index']);
    Route::post('wholesales', [ClientWholesaleController::class, 'store']);
    Route::put('wholesales/{id}', [ClientWholesaleController::class, 'update']);
});

// Stock Movements
Route::middleware('jwt.auth')->prefix('stock-movements')->group(function () {
    Route::get('/',  [StockMovementController::class, 'index']);
    Route::post('/', [StockMovementController::class, 'store']);
});
