class AppUser {
  const AppUser({
    required this.id,
    required this.username,
    required this.fullName,
    required this.role,
    required this.permissions,
  });

  final int id;
  final String username;
  final String fullName;
  final String role;
  final List<String> permissions;

  factory AppUser.fromJson(Map<String, dynamic> json) {
    return AppUser(
      id: (json['id'] as num?)?.toInt() ?? 0,
      username: json['username']?.toString() ?? '',
      fullName: json['full_name']?.toString() ?? '',
      role: json['role']?.toString() ?? '',
      permissions: ((json['permissions'] as List?) ?? const [])
          .map((item) => item.toString())
          .toList(),
    );
  }
}

class DashboardData {
  const DashboardData({
    required this.role,
    required this.cards,
    this.companyName = '',
  });

  final String role;
  final Map<String, dynamic> cards;
  final String companyName;

  factory DashboardData.fromJson(Map<String, dynamic> json) {
    return DashboardData(
      role: json['role']?.toString() ?? '',
      cards: Map<String, dynamic>.from(json['cards'] as Map? ?? const {}),
      companyName: json['company_name']?.toString() ?? '',
    );
  }
}

class ClientEntity {
  const ClientEntity({
    required this.id,
    required this.name,
    required this.phone,
    required this.email,
    required this.address,
    required this.notes,
    required this.totalSales,
    required this.totalPaidSales,
    required this.outstanding,
    this.sales = const [],
  });

  final int id;
  final String name;
  final String phone;
  final String email;
  final String address;
  final String notes;
  final double totalSales;
  final double totalPaidSales;
  final double outstanding;
  final List<SaleEntity> sales;

  factory ClientEntity.fromJson(Map<String, dynamic> json) {
    return ClientEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      name: json['name']?.toString() ?? '',
      phone: json['phone']?.toString() ?? '',
      email: json['email']?.toString() ?? '',
      address: json['address']?.toString() ?? '',
      notes: json['notes']?.toString() ?? '',
      totalSales: (json['total_sales'] as num?)?.toDouble() ?? 0,
      totalPaidSales: (json['total_paid_sales'] as num?)?.toDouble() ?? 0,
      outstanding: (json['outstanding'] as num?)?.toDouble() ?? 0,
      sales: ((json['sales'] as List?) ?? const [])
          .map(
            (item) => SaleEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class ProductEntity {
  const ProductEntity({
    required this.id,
    required this.name,
    required this.sku,
    required this.unitPrice,
    required this.quantity,
    this.lowStockThreshold,
    required this.categoryId,
    required this.categoryName,
    required this.warehouseId,
    required this.warehouseName,
  });

  final int id;
  final String name;
  final String sku;
  final double unitPrice;
  final double quantity;
  final double? lowStockThreshold;
  final int? categoryId;
  final String categoryName;
  final int? warehouseId;
  final String warehouseName;

  factory ProductEntity.fromJson(Map<String, dynamic> json) {
    final category = Map<String, dynamic>.from(
      json['category'] as Map? ?? const {},
    );
    final warehouse = Map<String, dynamic>.from(
      json['warehouse'] as Map? ?? const {},
    );

    return ProductEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      name: json['name']?.toString() ?? '',
      sku: json['sku']?.toString() ?? '',
      unitPrice: (json['unit_price'] as num?)?.toDouble() ?? 0,
      quantity: (json['quantity'] as num?)?.toDouble() ?? 0,
      lowStockThreshold: (json['low_stock_threshold'] as num?)?.toDouble(),
      categoryId: (category['id'] as num?)?.toInt(),
      categoryName: category['name']?.toString() ?? '',
      warehouseId: (warehouse['id'] as num?)?.toInt(),
      warehouseName: warehouse['name']?.toString() ?? '',
    );
  }
}

class ProductLabelSettingsEntity {
  const ProductLabelSettingsEntity({
    required this.showCompanyName,
    required this.showProductName,
    required this.showSku,
    required this.showPrice,
    required this.pricePrefix,
    required this.currency,
    required this.companyName,
    required this.defaultWMm,
    required this.defaultHMm,
    required this.defaultBarcodeHMm,
    required this.defaultCopies,
  });

  final bool showCompanyName;
  final bool showProductName;
  final bool showSku;
  final bool showPrice;
  final String pricePrefix;
  final String currency;
  final String companyName;
  final int defaultWMm;
  final int defaultHMm;
  final int defaultBarcodeHMm;
  final int defaultCopies;

  factory ProductLabelSettingsEntity.fromJson(Map<String, dynamic> json) {
    return ProductLabelSettingsEntity(
      showCompanyName: json['show_company_name'] == true,
      showProductName: json['show_product_name'] == true,
      showSku: json['show_sku'] == true,
      showPrice: json['show_price'] == true,
      pricePrefix: json['price_prefix']?.toString() ?? '',
      currency: json['currency']?.toString() ?? '',
      companyName: json['company_name']?.toString() ?? '',
      defaultWMm: (json['default_w_mm'] as num?)?.toInt() ?? 40,
      defaultHMm: (json['default_h_mm'] as num?)?.toInt() ?? 30,
      defaultBarcodeHMm: (json['default_barcode_h_mm'] as num?)?.toInt() ?? 20,
      defaultCopies: (json['default_copies'] as num?)?.toInt() ?? 1,
    );
  }
}

class ProductCodePreviewEntity {
  const ProductCodePreviewEntity({
    required this.product,
    required this.value,
    required this.labelSettings,
    required this.printUrl,
  });

  final ProductEntity product;
  final String value;
  final ProductLabelSettingsEntity labelSettings;
  final String printUrl;

  factory ProductCodePreviewEntity.fromJson(Map<String, dynamic> json) {
    return ProductCodePreviewEntity(
      product: ProductEntity.fromJson(
        Map<String, dynamic>.from(json['product'] as Map? ?? const {}),
      ),
      value: json['value']?.toString() ?? '',
      labelSettings: ProductLabelSettingsEntity.fromJson(
        Map<String, dynamic>.from(json['label_settings'] as Map? ?? const {}),
      ),
      printUrl: json['print_url']?.toString() ?? '',
    );
  }
}

class BarcodeLookupEntity {
  const BarcodeLookupEntity({required this.barcodeCode, required this.product});

  final String barcodeCode;
  final ProductEntity product;

  factory BarcodeLookupEntity.fromJson(Map<String, dynamic> json) {
    return BarcodeLookupEntity(
      barcodeCode: json['barcode_code']?.toString() ?? '',
      product: ProductEntity.fromJson(
        Map<String, dynamic>.from(json['product'] as Map? ?? const {}),
      ),
    );
  }
}

class ProductSerialEntity {
  const ProductSerialEntity({
    required this.id,
    required this.productId,
    required this.code,
    required this.warehouseId,
    required this.warehouseName,
    required this.status,
    required this.soldAt,
    required this.saleId,
    required this.saleDate,
    required this.createdAt,
  });

  final int id;
  final int productId;
  final String code;
  final int? warehouseId;
  final String warehouseName;
  final String status;
  final String soldAt;
  final int? saleId;
  final String saleDate;
  final String createdAt;

  factory ProductSerialEntity.fromJson(Map<String, dynamic> json) {
    final warehouse = Map<String, dynamic>.from(
      json['warehouse'] as Map? ?? const {},
    );

    return ProductSerialEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      productId: (json['product_id'] as num?)?.toInt() ?? 0,
      code: json['code']?.toString() ?? '',
      warehouseId: (warehouse['id'] as num?)?.toInt(),
      warehouseName: warehouse['name']?.toString() ?? '',
      status: json['status']?.toString() ?? 'in_stock',
      soldAt: json['sold_at']?.toString() ?? '',
      saleId: (json['sale_id'] as num?)?.toInt(),
      saleDate: json['sale_date']?.toString() ?? '',
      createdAt: json['created_at']?.toString() ?? '',
    );
  }
}

class ProductSerialSummaryEntity {
  const ProductSerialSummaryEntity({
    required this.total,
    required this.inStock,
    required this.sold,
  });

  final int total;
  final int inStock;
  final int sold;

  factory ProductSerialSummaryEntity.fromJson(Map<String, dynamic> json) {
    return ProductSerialSummaryEntity(
      total: (json['total'] as num?)?.toInt() ?? 0,
      inStock: (json['in_stock'] as num?)?.toInt() ?? 0,
      sold: (json['sold'] as num?)?.toInt() ?? 0,
    );
  }
}

class ProductSerialsResult {
  const ProductSerialsResult({
    required this.product,
    required this.items,
    required this.page,
    required this.lastPage,
    required this.total,
    required this.summary,
  });

  final ProductEntity product;
  final List<ProductSerialEntity> items;
  final int page;
  final int lastPage;
  final int total;
  final ProductSerialSummaryEntity summary;
}

class CashAccountEntity {
  const CashAccountEntity({
    required this.id,
    required this.name,
    required this.managerName,
    required this.openingBalance,
    required this.balance,
    this.managerId,
    this.transactionsTotal = 0,
    this.createdAt = '',
    this.updatedAt = '',
  });

  final int id;
  final String name;
  final String managerName;
  final double openingBalance;
  final double balance;
  final int? managerId;
  final double transactionsTotal;
  final String createdAt;
  final String updatedAt;

  factory CashAccountEntity.fromJson(Map<String, dynamic> json) {
    return CashAccountEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      name: json['name']?.toString() ?? '',
      managerName: json['manager_name']?.toString() ?? '',
      openingBalance: (json['opening_balance'] as num?)?.toDouble() ?? 0,
      balance: (json['balance'] as num?)?.toDouble() ?? 0,
      managerId: (json['manager_id'] as num?)?.toInt(),
      transactionsTotal: (json['transactions_total'] as num?)?.toDouble() ?? 0,
      createdAt: json['created_at']?.toString() ?? '',
      updatedAt: json['updated_at']?.toString() ?? '',
    );
  }
}

class CashTransactionEntity {
  const CashTransactionEntity({
    required this.id,
    required this.accountId,
    required this.amount,
    required this.signedAmount,
    required this.direction,
    required this.category,
    required this.categoryLabel,
    required this.description,
    required this.createdAt,
    required this.userId,
    required this.userName,
  });

  final int id;
  final int accountId;
  final double amount;
  final double signedAmount;
  final String direction;
  final String category;
  final String categoryLabel;
  final String description;
  final String createdAt;
  final int userId;
  final String userName;

  factory CashTransactionEntity.fromJson(Map<String, dynamic> json) {
    final user = Map<String, dynamic>.from(json['user'] as Map? ?? const {});

    return CashTransactionEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      accountId: (json['account_id'] as num?)?.toInt() ?? 0,
      amount: (json['amount'] as num?)?.toDouble() ?? 0,
      signedAmount: (json['signed_amount'] as num?)?.toDouble() ?? 0,
      direction: json['direction']?.toString() ?? 'in',
      category: json['category']?.toString() ?? 'deposit',
      categoryLabel: json['category_label']?.toString() ?? '',
      description: json['description']?.toString() ?? '',
      createdAt: json['created_at']?.toString() ?? '',
      userId: (user['id'] as num?)?.toInt() ?? 0,
      userName: user['name']?.toString() ?? '',
    );
  }
}

class CashAccountSummaryEntity {
  const CashAccountSummaryEntity({
    required this.transactionsCount,
    required this.totalIn,
    required this.totalOut,
    required this.netTransactions,
  });

  final int transactionsCount;
  final double totalIn;
  final double totalOut;
  final double netTransactions;

  factory CashAccountSummaryEntity.fromJson(Map<String, dynamic> json) {
    return CashAccountSummaryEntity(
      transactionsCount: (json['transactions_count'] as num?)?.toInt() ?? 0,
      totalIn: (json['total_in'] as num?)?.toDouble() ?? 0,
      totalOut: (json['total_out'] as num?)?.toDouble() ?? 0,
      netTransactions: (json['net_transactions'] as num?)?.toDouble() ?? 0,
    );
  }
}

class CashAccountFiltersEntity {
  const CashAccountFiltersEntity({
    required this.dateFrom,
    required this.dateTo,
    required this.search,
    required this.category,
    required this.limit,
  });

  final String dateFrom;
  final String dateTo;
  final String search;
  final String category;
  final int limit;

  factory CashAccountFiltersEntity.fromJson(Map<String, dynamic> json) {
    return CashAccountFiltersEntity(
      dateFrom: json['date_from']?.toString() ?? '',
      dateTo: json['date_to']?.toString() ?? '',
      search: json['search']?.toString() ?? '',
      category: json['category']?.toString() ?? '',
      limit: (json['limit'] as num?)?.toInt() ?? 60,
    );
  }
}

class CashAccountDetailsEntity {
  const CashAccountDetailsEntity({
    required this.account,
    required this.summary,
    required this.filters,
    required this.transactions,
  });

  final CashAccountEntity account;
  final CashAccountSummaryEntity summary;
  final CashAccountFiltersEntity filters;
  final List<CashTransactionEntity> transactions;

  factory CashAccountDetailsEntity.fromJson(Map<String, dynamic> json) {
    return CashAccountDetailsEntity(
      account: CashAccountEntity.fromJson(
        Map<String, dynamic>.from(json['account'] as Map? ?? const {}),
      ),
      summary: CashAccountSummaryEntity.fromJson(
        Map<String, dynamic>.from(json['summary'] as Map? ?? const {}),
      ),
      filters: CashAccountFiltersEntity.fromJson(
        Map<String, dynamic>.from(json['filters'] as Map? ?? const {}),
      ),
      transactions: ((json['transactions'] as List?) ?? const [])
          .map(
            (item) => CashTransactionEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class InvoiceItemEntity {
  const InvoiceItemEntity({
    required this.id,
    required this.productId,
    required this.productName,
    required this.sku,
    required this.description,
    required this.quantity,
    required this.unitPrice,
    required this.lineTotal,
  });

  final int? id;
  final int productId;
  final String productName;
  final String sku;
  final String description;
  final double quantity;
  final double unitPrice;
  final double lineTotal;

  factory InvoiceItemEntity.fromJson(Map<String, dynamic> json) {
    return InvoiceItemEntity(
      id: (json['id'] as num?)?.toInt(),
      productId: (json['product_id'] as num?)?.toInt() ?? 0,
      productName: json['product_name']?.toString() ?? '',
      sku: json['sku']?.toString() ?? '',
      description: json['description']?.toString() ?? '',
      quantity: (json['quantity'] as num?)?.toDouble() ?? 0,
      unitPrice:
          ((json['unit_price'] ?? json['unit_cost']) as num?)?.toDouble() ?? 0,
      lineTotal: (json['line_total'] as num?)?.toDouble() ?? 0,
    );
  }
}

class InvoicePartyEntity {
  const InvoicePartyEntity({
    required this.name,
    required this.phone,
    required this.address,
  });

  final String name;
  final String phone;
  final String address;

  factory InvoicePartyEntity.fromJson(Map<String, dynamic> json) {
    return InvoicePartyEntity(
      name: json['name']?.toString() ?? '',
      phone: json['phone']?.toString() ?? '',
      address: json['address']?.toString() ?? '',
    );
  }
}

class InvoiceCompanyEntity {
  const InvoiceCompanyEntity({
    required this.name,
    required this.phone,
    required this.address,
    required this.showName,
    required this.showPhone,
    required this.showAddress,
    required this.showThanks,
    required this.logoUrl,
  });

  final String name;
  final String phone;
  final String address;
  final bool showName;
  final bool showPhone;
  final bool showAddress;
  final bool showThanks;
  final String logoUrl;

  factory InvoiceCompanyEntity.fromJson(Map<String, dynamic> json) {
    return InvoiceCompanyEntity(
      name: json['name']?.toString() ?? '',
      phone: json['phone']?.toString() ?? '',
      address: json['address']?.toString() ?? '',
      showName: json['show_name'] == true,
      showPhone: json['show_phone'] == true,
      showAddress: json['show_address'] == true,
      showThanks: json['show_thanks'] == true,
      logoUrl: json['logo_url']?.toString() ?? '',
    );
  }
}

class InvoicePrintSettingsEntity {
  const InvoicePrintSettingsEntity({
    required this.defaultMode,
    required this.copies,
    required this.pageMarginMm,
    required this.thermalWidthMm,
    required this.autoPrint,
  });

  final String defaultMode;
  final int copies;
  final int pageMarginMm;
  final int thermalWidthMm;
  final bool autoPrint;

  factory InvoicePrintSettingsEntity.fromJson(Map<String, dynamic> json) {
    return InvoicePrintSettingsEntity(
      defaultMode: json['default_mode']?.toString() ?? 'a4',
      copies: (json['copies'] as num?)?.toInt() ?? 1,
      pageMarginMm: (json['page_margin_mm'] as num?)?.toInt() ?? 10,
      thermalWidthMm: (json['thermal_width_mm'] as num?)?.toInt() ?? 80,
      autoPrint: json['auto_print'] == true,
    );
  }
}

class InvoicePrintUrlsEntity {
  const InvoicePrintUrlsEntity({
    required this.a4,
    required this.thermal,
    required this.thermalLandscape,
  });

  final String a4;
  final String thermal;
  final String thermalLandscape;

  factory InvoicePrintUrlsEntity.fromJson(Map<String, dynamic> json) {
    return InvoicePrintUrlsEntity(
      a4: json['a4']?.toString() ?? '',
      thermal: json['thermal']?.toString() ?? '',
      thermalLandscape: json['thermal_landscape']?.toString() ?? '',
    );
  }
}

class InvoicePrintEntity {
  const InvoicePrintEntity({
    required this.type,
    required this.title,
    required this.invoiceNumberLabel,
    required this.invoiceNumber,
    required this.invoiceDateLabel,
    required this.invoiceDate,
    required this.partyLabel,
    required this.party,
    required this.company,
    required this.printSettings,
    required this.urls,
    required this.totalAmount,
    required this.amountPaid,
    required this.dueAmount,
    required this.notes,
    required this.items,
  });

  final String type;
  final String title;
  final String invoiceNumberLabel;
  final String invoiceNumber;
  final String invoiceDateLabel;
  final String invoiceDate;
  final String partyLabel;
  final InvoicePartyEntity party;
  final InvoiceCompanyEntity company;
  final InvoicePrintSettingsEntity printSettings;
  final InvoicePrintUrlsEntity urls;
  final double totalAmount;
  final double amountPaid;
  final double dueAmount;
  final String notes;
  final List<InvoiceItemEntity> items;

  factory InvoicePrintEntity.fromJson(Map<String, dynamic> json) {
    final totals = Map<String, dynamic>.from(
      json['totals'] as Map? ?? const {},
    );

    return InvoicePrintEntity(
      type: json['type']?.toString() ?? '',
      title: json['title']?.toString() ?? '',
      invoiceNumberLabel: json['invoice_number_label']?.toString() ?? '',
      invoiceNumber: json['invoice_number']?.toString() ?? '',
      invoiceDateLabel: json['invoice_date_label']?.toString() ?? '',
      invoiceDate: json['invoice_date']?.toString() ?? '',
      partyLabel: json['party_label']?.toString() ?? '',
      party: InvoicePartyEntity.fromJson(
        Map<String, dynamic>.from(json['party'] as Map? ?? const {}),
      ),
      company: InvoiceCompanyEntity.fromJson(
        Map<String, dynamic>.from(json['company'] as Map? ?? const {}),
      ),
      printSettings: InvoicePrintSettingsEntity.fromJson(
        Map<String, dynamic>.from(json['print_settings'] as Map? ?? const {}),
      ),
      urls: InvoicePrintUrlsEntity.fromJson(
        Map<String, dynamic>.from(json['urls'] as Map? ?? const {}),
      ),
      totalAmount: (totals['total_amount'] as num?)?.toDouble() ?? 0,
      amountPaid: (totals['amount_paid'] as num?)?.toDouble() ?? 0,
      dueAmount: (totals['due_amount'] as num?)?.toDouble() ?? 0,
      notes: json['notes']?.toString() ?? '',
      items: ((json['items'] as List?) ?? const [])
          .map(
            (item) => InvoiceItemEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class SaleEntity {
  const SaleEntity({
    required this.id,
    required this.clientId,
    required this.clientName,
    required this.userId,
    required this.userName,
    required this.cashAccountId,
    required this.amount,
    required this.amountPaid,
    required this.saleDate,
    required this.status,
    required this.notes,
    required this.itemsCount,
    required this.items,
  });

  final int id;
  final int clientId;
  final String clientName;
  final int userId;
  final String userName;
  final int? cashAccountId;
  final double amount;
  final double amountPaid;
  final String saleDate;
  final String status;
  final String notes;
  final int itemsCount;
  final List<InvoiceItemEntity> items;

  factory SaleEntity.fromJson(Map<String, dynamic> json) {
    final client = Map<String, dynamic>.from(
      json['client'] as Map? ?? const {},
    );
    final user = Map<String, dynamic>.from(json['user'] as Map? ?? const {});

    return SaleEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      clientId: (client['id'] as num?)?.toInt() ?? 0,
      clientName: client['name']?.toString() ?? '',
      userId: (user['id'] as num?)?.toInt() ?? 0,
      userName: user['name']?.toString() ?? '',
      cashAccountId: (json['cash_account_id'] as num?)?.toInt(),
      amount: (json['amount'] as num?)?.toDouble() ?? 0,
      amountPaid: (json['amount_paid'] as num?)?.toDouble() ?? 0,
      saleDate: json['sale_date']?.toString() ?? '',
      status: json['status']?.toString() ?? '',
      notes: json['notes']?.toString() ?? '',
      itemsCount: (json['items_count'] as num?)?.toInt() ?? 0,
      items: ((json['items'] as List?) ?? const [])
          .map(
            (item) => InvoiceItemEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class PurchaseEntity {
  const PurchaseEntity({
    required this.id,
    required this.orderNumber,
    required this.supplierId,
    required this.supplierName,
    required this.warehouseId,
    required this.warehouseName,
    required this.userId,
    required this.userName,
    required this.paymentStatus,
    required this.cashAccountId,
    required this.cashTransactionId,
    required this.amountPaid,
    required this.totalAmount,
    required this.orderDate,
    required this.dueDate,
    required this.notes,
    required this.items,
  });

  final int id;
  final String orderNumber;
  final int supplierId;
  final String supplierName;
  final int? warehouseId;
  final String warehouseName;
  final int userId;
  final String userName;
  final String paymentStatus;
  final int? cashAccountId;
  final int? cashTransactionId;
  final double amountPaid;
  final double totalAmount;
  final String orderDate;
  final String dueDate;
  final String notes;
  final List<InvoiceItemEntity> items;

  factory PurchaseEntity.fromJson(Map<String, dynamic> json) {
    final supplier = Map<String, dynamic>.from(
      json['supplier'] as Map? ?? const {},
    );
    final warehouse = Map<String, dynamic>.from(
      json['warehouse'] as Map? ?? const {},
    );
    final user = Map<String, dynamic>.from(json['user'] as Map? ?? const {});

    return PurchaseEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      orderNumber: json['order_number']?.toString() ?? '',
      supplierId: (supplier['id'] as num?)?.toInt() ?? 0,
      supplierName: supplier['name']?.toString() ?? '',
      warehouseId: (warehouse['id'] as num?)?.toInt(),
      warehouseName: warehouse['name']?.toString() ?? '',
      userId: (user['id'] as num?)?.toInt() ?? 0,
      userName: user['name']?.toString() ?? '',
      paymentStatus: json['payment_status']?.toString() ?? '',
      cashAccountId: (json['cash_account_id'] as num?)?.toInt(),
      cashTransactionId: (json['cash_transaction_id'] as num?)?.toInt(),
      amountPaid: (json['amount_paid'] as num?)?.toDouble() ?? 0,
      totalAmount: (json['total_amount'] as num?)?.toDouble() ?? 0,
      orderDate: json['order_date']?.toString() ?? '',
      dueDate: json['due_date']?.toString() ?? '',
      notes: json['notes']?.toString() ?? '',
      items: ((json['items'] as List?) ?? const [])
          .map(
            (item) => InvoiceItemEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class SupplierOrderEntity {
  const SupplierOrderEntity({
    required this.id,
    required this.orderNumber,
    required this.orderDate,
    required this.paymentStatus,
    required this.amountPaid,
    required this.totalAmount,
    required this.itemsCount,
    required this.warehouseName,
    required this.userName,
  });

  final int id;
  final String orderNumber;
  final String orderDate;
  final String paymentStatus;
  final double amountPaid;
  final double totalAmount;
  final int itemsCount;
  final String warehouseName;
  final String userName;

  factory SupplierOrderEntity.fromJson(Map<String, dynamic> json) {
    return SupplierOrderEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      orderNumber: json['order_number']?.toString() ?? '',
      orderDate: json['order_date']?.toString() ?? '',
      paymentStatus: json['payment_status']?.toString() ?? '',
      amountPaid: (json['amount_paid'] as num?)?.toDouble() ?? 0,
      totalAmount: (json['total_amount'] as num?)?.toDouble() ?? 0,
      itemsCount: (json['items_count'] as num?)?.toInt() ?? 0,
      warehouseName: json['warehouse_name']?.toString() ?? '',
      userName: json['user_name']?.toString() ?? '',
    );
  }
}

class SupplierEntity {
  const SupplierEntity({
    required this.id,
    required this.name,
    required this.contactName,
    required this.phone,
    required this.email,
    required this.address,
    required this.notes,
    required this.totalPurchases,
    required this.totalPaid,
    required this.outstanding,
    required this.ordersCount,
    required this.lastOrderDate,
    required this.orders,
  });

  final int id;
  final String name;
  final String contactName;
  final String phone;
  final String email;
  final String address;
  final String notes;
  final double totalPurchases;
  final double totalPaid;
  final double outstanding;
  final int ordersCount;
  final String lastOrderDate;
  final List<SupplierOrderEntity> orders;

  factory SupplierEntity.fromJson(Map<String, dynamic> json) {
    return SupplierEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      name: json['name']?.toString() ?? '',
      contactName: json['contact_name']?.toString() ?? '',
      phone: json['phone']?.toString() ?? '',
      email: json['email']?.toString() ?? '',
      address: json['address']?.toString() ?? '',
      notes: json['notes']?.toString() ?? '',
      totalPurchases: (json['total_purchases'] as num?)?.toDouble() ?? 0,
      totalPaid: (json['total_paid'] as num?)?.toDouble() ?? 0,
      outstanding: (json['outstanding'] as num?)?.toDouble() ?? 0,
      ordersCount: (json['orders_count'] as num?)?.toInt() ?? 0,
      lastOrderDate: json['last_order_date']?.toString() ?? '',
      orders: ((json['orders'] as List?) ?? const [])
          .map(
            (item) => SupplierOrderEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class ExpenseEntity {
  const ExpenseEntity({
    required this.id,
    required this.title,
    required this.description,
    required this.amount,
    required this.expenseDate,
    required this.priority,
    required this.cashTransactionId,
    required this.cashAccountId,
    required this.cashAccountName,
    required this.userId,
    required this.userName,
  });

  final int id;
  final String title;
  final String description;
  final double amount;
  final String expenseDate;
  final String priority;
  final int? cashTransactionId;
  final int? cashAccountId;
  final String cashAccountName;
  final int userId;
  final String userName;

  factory ExpenseEntity.fromJson(Map<String, dynamic> json) {
    final user = Map<String, dynamic>.from(json['user'] as Map? ?? const {});
    final cashAccount = Map<String, dynamic>.from(
      json['cash_account'] as Map? ?? const {},
    );

    return ExpenseEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      title: json['title']?.toString() ?? '',
      description: json['description']?.toString() ?? '',
      amount: (json['amount'] as num?)?.toDouble() ?? 0,
      expenseDate: json['expense_date']?.toString() ?? '',
      priority: json['priority']?.toString() ?? '',
      cashTransactionId: (json['cash_transaction_id'] as num?)?.toInt(),
      cashAccountId: (cashAccount['id'] as num?)?.toInt(),
      cashAccountName: cashAccount['name']?.toString() ?? '',
      userId: (user['id'] as num?)?.toInt() ?? 0,
      userName: user['name']?.toString() ?? '',
    );
  }
}

class ExpenseSummary {
  const ExpenseSummary({
    required this.totalAmount,
    required this.criticalTotal,
    required this.importantTotal,
    required this.optionalTotal,
  });

  final double totalAmount;
  final double criticalTotal;
  final double importantTotal;
  final double optionalTotal;

  factory ExpenseSummary.fromJson(Map<String, dynamic> json) {
    return ExpenseSummary(
      totalAmount: (json['total_amount'] as num?)?.toDouble() ?? 0,
      criticalTotal: (json['critical_total'] as num?)?.toDouble() ?? 0,
      importantTotal: (json['important_total'] as num?)?.toDouble() ?? 0,
      optionalTotal: (json['optional_total'] as num?)?.toDouble() ?? 0,
    );
  }
}

class ExpensesListResult {
  const ExpensesListResult({
    required this.items,
    required this.page,
    required this.lastPage,
    required this.total,
    required this.summary,
  });

  final List<ExpenseEntity> items;
  final int page;
  final int lastPage;
  final int total;
  final ExpenseSummary summary;
}

class EmployeePaymentEntity {
  const EmployeePaymentEntity({
    required this.id,
    required this.employeeId,
    required this.amount,
    required this.paymentDate,
    required this.type,
    required this.reference,
    required this.notes,
    required this.cashAccountId,
    required this.cashAccountName,
    required this.cashTransactionId,
    required this.userId,
    required this.userName,
  });

  final int id;
  final int employeeId;
  final double amount;
  final String paymentDate;
  final String type;
  final String reference;
  final String notes;
  final int? cashAccountId;
  final String cashAccountName;
  final int? cashTransactionId;
  final int userId;
  final String userName;

  factory EmployeePaymentEntity.fromJson(Map<String, dynamic> json) {
    final user = Map<String, dynamic>.from(json['user'] as Map? ?? const {});
    final cashAccount = Map<String, dynamic>.from(
      json['cash_account'] as Map? ?? const {},
    );

    return EmployeePaymentEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      employeeId: (json['employee_id'] as num?)?.toInt() ?? 0,
      amount: (json['amount'] as num?)?.toDouble() ?? 0,
      paymentDate: json['payment_date']?.toString() ?? '',
      type: json['type']?.toString() ?? 'salary',
      reference: json['reference']?.toString() ?? '',
      notes: json['notes']?.toString() ?? '',
      cashAccountId: (cashAccount['id'] as num?)?.toInt(),
      cashAccountName: cashAccount['name']?.toString() ?? '',
      cashTransactionId: (json['cash_transaction_id'] as num?)?.toInt(),
      userId: (user['id'] as num?)?.toInt() ?? 0,
      userName: user['name']?.toString() ?? '',
    );
  }
}

class EmployeeEntity {
  const EmployeeEntity({
    required this.id,
    required this.name,
    required this.phone,
    required this.jobTitle,
    required this.salary,
    required this.payDay,
    required this.salaryEffectiveDate,
    required this.accruedCarry,
    required this.lastRaiseAmount,
    required this.lastRaiseDate,
    required this.hireDate,
    required this.status,
    required this.notes,
    required this.paidMonth,
    required this.totalPaid,
    required this.totalDeductions,
    required this.lastPayDate,
    required this.accruedTotal,
    required this.balance,
    required this.balanceState,
    required this.balanceLabel,
    required this.nextPayDate,
    required this.nextPayLabel,
    required this.daysUntilPay,
    required this.daysUntilLabel,
    required this.payments,
  });

  final int id;
  final String name;
  final String phone;
  final String jobTitle;
  final double salary;
  final int payDay;
  final String salaryEffectiveDate;
  final double accruedCarry;
  final double lastRaiseAmount;
  final String lastRaiseDate;
  final String hireDate;
  final String status;
  final String notes;
  final double paidMonth;
  final double totalPaid;
  final double totalDeductions;
  final String lastPayDate;
  final double accruedTotal;
  final double balance;
  final String balanceState;
  final String balanceLabel;
  final String nextPayDate;
  final String nextPayLabel;
  final int daysUntilPay;
  final String daysUntilLabel;
  final List<EmployeePaymentEntity> payments;

  factory EmployeeEntity.fromJson(Map<String, dynamic> json) {
    return EmployeeEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      name: json['name']?.toString() ?? '',
      phone: json['phone']?.toString() ?? '',
      jobTitle: json['job_title']?.toString() ?? '',
      salary: (json['salary'] as num?)?.toDouble() ?? 0,
      payDay: (json['pay_day'] as num?)?.toInt() ?? 1,
      salaryEffectiveDate: json['salary_effective_date']?.toString() ?? '',
      accruedCarry: (json['accrued_carry'] as num?)?.toDouble() ?? 0,
      lastRaiseAmount: (json['last_raise_amount'] as num?)?.toDouble() ?? 0,
      lastRaiseDate: json['last_raise_date']?.toString() ?? '',
      hireDate: json['hire_date']?.toString() ?? '',
      status: json['status']?.toString() ?? 'active',
      notes: json['notes']?.toString() ?? '',
      paidMonth: (json['paid_month'] as num?)?.toDouble() ?? 0,
      totalPaid: (json['total_paid'] as num?)?.toDouble() ?? 0,
      totalDeductions: (json['total_deductions'] as num?)?.toDouble() ?? 0,
      lastPayDate: json['last_pay_date']?.toString() ?? '',
      accruedTotal: (json['accrued_total'] as num?)?.toDouble() ?? 0,
      balance: (json['balance'] as num?)?.toDouble() ?? 0,
      balanceState: json['balance_state']?.toString() ?? '',
      balanceLabel: json['balance_label']?.toString() ?? '',
      nextPayDate: json['next_pay_date']?.toString() ?? '',
      nextPayLabel: json['next_pay_label']?.toString() ?? '',
      daysUntilPay: (json['days_until_pay'] as num?)?.toInt() ?? 0,
      daysUntilLabel: json['days_until_label']?.toString() ?? '',
      payments: ((json['payments'] as List?) ?? const [])
          .map(
            (item) => EmployeePaymentEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class EmployeesSummary {
  const EmployeesSummary({
    required this.employeesCount,
    required this.totalSalaries,
    required this.totalPaidThisMonth,
    required this.totalOutstanding,
    required this.totalDeductions,
  });

  final int employeesCount;
  final double totalSalaries;
  final double totalPaidThisMonth;
  final double totalOutstanding;
  final double totalDeductions;

  factory EmployeesSummary.fromJson(Map<String, dynamic> json) {
    return EmployeesSummary(
      employeesCount: (json['employees_count'] as num?)?.toInt() ?? 0,
      totalSalaries: (json['total_salaries'] as num?)?.toDouble() ?? 0,
      totalPaidThisMonth:
          (json['total_paid_this_month'] as num?)?.toDouble() ?? 0,
      totalOutstanding: (json['total_outstanding'] as num?)?.toDouble() ?? 0,
      totalDeductions: (json['total_deductions'] as num?)?.toDouble() ?? 0,
    );
  }
}

class EmployeesListResult {
  const EmployeesListResult({
    required this.items,
    required this.page,
    required this.lastPage,
    required this.total,
    required this.summary,
  });

  final List<EmployeeEntity> items;
  final int page;
  final int lastPage;
  final int total;
  final EmployeesSummary summary;
}

class ManagedUserEntity {
  const ManagedUserEntity({
    required this.id,
    required this.username,
    required this.fullName,
    required this.role,
    required this.createdAt,
    required this.permissions,
  });

  final int id;
  final String username;
  final String fullName;
  final String role;
  final String createdAt;
  final List<String> permissions;

  factory ManagedUserEntity.fromJson(Map<String, dynamic> json) {
    return ManagedUserEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      username: json['username']?.toString() ?? '',
      fullName: json['full_name']?.toString() ?? '',
      role: json['role']?.toString() ?? '',
      createdAt: json['created_at']?.toString() ?? '',
      permissions: ((json['permissions'] as List?) ?? const [])
          .map((item) => item.toString())
          .toList(),
    );
  }
}

class PermissionItemEntity {
  const PermissionItemEntity({required this.key, required this.label});

  final String key;
  final String label;

  factory PermissionItemEntity.fromJson(Map<String, dynamic> json) {
    return PermissionItemEntity(
      key: json['key']?.toString() ?? '',
      label: json['label']?.toString() ?? '',
    );
  }
}

class PermissionGroupEntity {
  const PermissionGroupEntity({
    required this.key,
    required this.label,
    required this.permissions,
  });

  final String key;
  final String label;
  final List<PermissionItemEntity> permissions;

  factory PermissionGroupEntity.fromJson(Map<String, dynamic> json) {
    return PermissionGroupEntity(
      key: json['key']?.toString() ?? '',
      label: json['label']?.toString() ?? '',
      permissions: ((json['permissions'] as List?) ?? const [])
          .map(
            (item) => PermissionItemEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class SettingsSummaryEntity {
  const SettingsSummaryEntity({
    required this.usersCount,
    required this.adminsCount,
    required this.salesUsersCount,
    required this.permissionsCount,
  });

  final int usersCount;
  final int adminsCount;
  final int salesUsersCount;
  final int permissionsCount;

  factory SettingsSummaryEntity.fromJson(Map<String, dynamic> json) {
    return SettingsSummaryEntity(
      usersCount: (json['users_count'] as num?)?.toInt() ?? 0,
      adminsCount: (json['admins_count'] as num?)?.toInt() ?? 0,
      salesUsersCount: (json['sales_users_count'] as num?)?.toInt() ?? 0,
      permissionsCount: (json['permissions_count'] as num?)?.toInt() ?? 0,
    );
  }
}

class SubscriptionOverviewEntity {
  const SubscriptionOverviewEntity({
    required this.clientCode,
    required this.companyName,
    required this.phoneNumber,
    required this.subscriptionStartDate,
    required this.subscriptionEndDate,
    required this.totalDays,
    required this.remainingDays,
    required this.expired,
    required this.statusLabel,
  });

  final String clientCode;
  final String companyName;
  final String phoneNumber;
  final String subscriptionStartDate;
  final String subscriptionEndDate;
  final int? totalDays;
  final int? remainingDays;
  final bool expired;
  final String statusLabel;

  factory SubscriptionOverviewEntity.fromJson(Map<String, dynamic> json) {
    return SubscriptionOverviewEntity(
      clientCode: json['client_code']?.toString() ?? '',
      companyName: json['company_name']?.toString() ?? '',
      phoneNumber: json['phone_number']?.toString() ?? '',
      subscriptionStartDate:
          json['subscription_start_date']?.toString() ?? '',
      subscriptionEndDate: json['subscription_end_date']?.toString() ?? '',
      totalDays: (json['total_days'] as num?)?.toInt(),
      remainingDays:
          (json['remaining_days'] as num?)?.toInt() ??
          (json['days_remaining'] as num?)?.toInt(),
      expired: json['expired'] == true,
      statusLabel: json['status_label']?.toString() ?? '',
    );
  }
}

class MaintenanceTargetEntity {
  const MaintenanceTargetEntity({
    required this.table,
    required this.label,
    required this.count,
  });

  final String table;
  final String label;
  final int count;

  factory MaintenanceTargetEntity.fromJson(Map<String, dynamic> json) {
    return MaintenanceTargetEntity(
      table: json['table']?.toString() ?? '',
      label: json['label']?.toString() ?? '',
      count: (json['count'] as num?)?.toInt() ?? 0,
    );
  }
}

class MaintenanceOverviewEntity {
  const MaintenanceOverviewEntity({
    required this.backupLimitMb,
    required this.resetRowsCount,
    required this.targets,
    required this.restoreSupported,
    required this.exportSupported,
  });

  final int backupLimitMb;
  final int resetRowsCount;
  final List<MaintenanceTargetEntity> targets;
  final bool restoreSupported;
  final bool exportSupported;

  factory MaintenanceOverviewEntity.fromJson(Map<String, dynamic> json) {
    return MaintenanceOverviewEntity(
      backupLimitMb: (json['backup_limit_mb'] as num?)?.toInt() ?? 5,
      resetRowsCount: (json['reset_rows_count'] as num?)?.toInt() ?? 0,
      targets: ((json['targets'] as List?) ?? const [])
          .map(
            (item) => MaintenanceTargetEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
      restoreSupported: json['restore_supported'] == true,
      exportSupported: json['export_supported'] == true,
    );
  }
}

class PrintingSettingsEntity {
  const PrintingSettingsEntity({
    required this.companyName,
    required this.companyPhone,
    required this.companyAddress,
    required this.printShowCompanyName,
    required this.printShowCompanyPhone,
    required this.printShowCompanyAddress,
    required this.printShowThanks,
    required this.printLogoUrl,
    required this.printDefaultMode,
    required this.printCopies,
    required this.printPageMarginMm,
    required this.printThermalWidthMm,
    required this.printAutoprint,
    required this.labelShowCompanyName,
    required this.labelShowProductName,
    required this.labelShowSku,
    required this.labelShowPrice,
    required this.labelPricePrefix,
    required this.labelCurrency,
    required this.labelDefaultWMm,
    required this.labelDefaultHMm,
    required this.labelDefaultBarcodeHMm,
    required this.labelDefaultCopies,
  });

  final String companyName;
  final String companyPhone;
  final String companyAddress;
  final bool printShowCompanyName;
  final bool printShowCompanyPhone;
  final bool printShowCompanyAddress;
  final bool printShowThanks;
  final String printLogoUrl;
  final String printDefaultMode;
  final int printCopies;
  final int printPageMarginMm;
  final int printThermalWidthMm;
  final bool printAutoprint;
  final bool labelShowCompanyName;
  final bool labelShowProductName;
  final bool labelShowSku;
  final bool labelShowPrice;
  final String labelPricePrefix;
  final String labelCurrency;
  final int labelDefaultWMm;
  final int labelDefaultHMm;
  final int labelDefaultBarcodeHMm;
  final int labelDefaultCopies;

  factory PrintingSettingsEntity.fromJson(Map<String, dynamic> json) {
    return PrintingSettingsEntity(
      companyName: json['company_name']?.toString() ?? '',
      companyPhone: json['company_phone']?.toString() ?? '',
      companyAddress: json['company_address']?.toString() ?? '',
      printShowCompanyName: json['print_show_company_name'] == true,
      printShowCompanyPhone: json['print_show_company_phone'] == true,
      printShowCompanyAddress: json['print_show_company_address'] == true,
      printShowThanks: json['print_show_thanks'] == true,
      printLogoUrl: json['print_logo_url']?.toString() ?? '',
      printDefaultMode: json['print_default_mode']?.toString() ?? 'a4',
      printCopies: (json['print_copies'] as num?)?.toInt() ?? 1,
      printPageMarginMm: (json['print_page_margin_mm'] as num?)?.toInt() ?? 10,
      printThermalWidthMm:
          (json['print_thermal_width_mm'] as num?)?.toInt() ?? 80,
      printAutoprint: json['print_autoprint'] == true,
      labelShowCompanyName: json['label_show_company_name'] == true,
      labelShowProductName: json['label_show_product_name'] == true,
      labelShowSku: json['label_show_sku'] == true,
      labelShowPrice: json['label_show_price'] == true,
      labelPricePrefix: json['label_price_prefix']?.toString() ?? '',
      labelCurrency: json['label_currency']?.toString() ?? '',
      labelDefaultWMm: (json['label_default_w_mm'] as num?)?.toInt() ?? 40,
      labelDefaultHMm: (json['label_default_h_mm'] as num?)?.toInt() ?? 30,
      labelDefaultBarcodeHMm:
          (json['label_default_barcode_h_mm'] as num?)?.toInt() ?? 20,
      labelDefaultCopies: (json['label_default_copies'] as num?)?.toInt() ?? 1,
    );
  }
}

class SettingsOverviewEntity {
  const SettingsOverviewEntity({
    required this.summary,
    required this.printing,
    required this.maintenance,
    required this.subscription,
    required this.permissionGroups,
    required this.users,
  });

  final SettingsSummaryEntity summary;
  final PrintingSettingsEntity printing;
  final MaintenanceOverviewEntity maintenance;
  final SubscriptionOverviewEntity? subscription;
  final List<PermissionGroupEntity> permissionGroups;
  final List<ManagedUserEntity> users;

  factory SettingsOverviewEntity.fromJson(Map<String, dynamic> json) {
    return SettingsOverviewEntity(
      summary: SettingsSummaryEntity.fromJson(
        Map<String, dynamic>.from(json['summary'] as Map? ?? const {}),
      ),
      printing: PrintingSettingsEntity.fromJson(
        Map<String, dynamic>.from(json['printing'] as Map? ?? const {}),
      ),
      maintenance: MaintenanceOverviewEntity.fromJson(
        Map<String, dynamic>.from(json['maintenance'] as Map? ?? const {}),
      ),
      subscription: json['subscription'] is Map
          ? SubscriptionOverviewEntity.fromJson(
              Map<String, dynamic>.from(json['subscription'] as Map),
            )
          : null,
      permissionGroups: ((json['permission_groups'] as List?) ?? const [])
          .map(
            (item) => PermissionGroupEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
      users: ((json['users'] as List?) ?? const [])
          .map(
            (item) => ManagedUserEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class BackupExportEntity {
  const BackupExportEntity({
    required this.filename,
    required this.sql,
    required this.sizeBytes,
  });

  final String filename;
  final String sql;
  final int sizeBytes;

  factory BackupExportEntity.fromJson(Map<String, dynamic> json) {
    return BackupExportEntity(
      filename: json['filename']?.toString() ?? 'backup.sql',
      sql: json['sql']?.toString() ?? '',
      sizeBytes: (json['size_bytes'] as num?)?.toInt() ?? 0,
    );
  }
}

class ChatMessageEntity {
  const ChatMessageEntity({
    required this.id,
    required this.userId,
    required this.userName,
    required this.username,
    required this.role,
    required this.message,
    required this.createdAt,
  });

  final int id;
  final int userId;
  final String userName;
  final String username;
  final String role;
  final String message;
  final String createdAt;

  factory ChatMessageEntity.fromJson(Map<String, dynamic> json) {
    final user = Map<String, dynamic>.from(json['user'] as Map? ?? const {});

    return ChatMessageEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      userId: (user['id'] as num?)?.toInt() ?? 0,
      userName: user['name']?.toString() ?? '',
      username: user['username']?.toString() ?? '',
      role: user['role']?.toString() ?? '',
      message: json['message']?.toString() ?? '',
      createdAt: json['created_at']?.toString() ?? '',
    );
  }
}

class ChatOverviewEntity {
  const ChatOverviewEntity({
    required this.currentUser,
    required this.totalMessages,
    required this.lastMessageAt,
    required this.items,
  });

  final AppUser currentUser;
  final int totalMessages;
  final String lastMessageAt;
  final List<ChatMessageEntity> items;

  factory ChatOverviewEntity.fromJson(Map<String, dynamic> json) {
    final summary = Map<String, dynamic>.from(
      json['summary'] as Map? ?? const {},
    );

    return ChatOverviewEntity(
      currentUser: AppUser.fromJson(
        Map<String, dynamic>.from(json['current_user'] as Map? ?? const {}),
      ),
      totalMessages: (summary['total_messages'] as num?)?.toInt() ?? 0,
      lastMessageAt: summary['last_message_at']?.toString() ?? '',
      items: ((json['items'] as List?) ?? const [])
          .map(
            (item) => ChatMessageEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class SimpleOptionEntity {
  const SimpleOptionEntity({required this.key, required this.label});

  final String key;
  final String label;

  factory SimpleOptionEntity.fromJson(Map<String, dynamic> json) {
    return SimpleOptionEntity(
      key: json['key']?.toString() ?? '',
      label: json['label']?.toString() ?? '',
    );
  }
}

class AuditLogEntity {
  const AuditLogEntity({
    required this.id,
    required this.userId,
    required this.userName,
    required this.action,
    required this.actionLabel,
    required this.entity,
    required this.entityLabel,
    required this.entityId,
    required this.details,
    required this.createdAt,
  });

  final int id;
  final int? userId;
  final String userName;
  final String action;
  final String actionLabel;
  final String entity;
  final String entityLabel;
  final int? entityId;
  final Map<String, dynamic> details;
  final String createdAt;

  factory AuditLogEntity.fromJson(Map<String, dynamic> json) {
    final user = Map<String, dynamic>.from(json['user'] as Map? ?? const {});
    return AuditLogEntity(
      id: (json['id'] as num?)?.toInt() ?? 0,
      userId: (user['id'] as num?)?.toInt(),
      userName: user['name']?.toString() ?? 'نظام',
      action: json['action']?.toString() ?? '',
      actionLabel: json['action_label']?.toString() ?? '',
      entity: json['entity']?.toString() ?? '',
      entityLabel: json['entity_label']?.toString() ?? '',
      entityId: (json['entity_id'] as num?)?.toInt(),
      details: _normalizeAuditLogDetails(json['details']),
      createdAt: json['created_at']?.toString() ?? '',
    );
  }

  static Map<String, dynamic> _normalizeAuditLogDetails(dynamic raw) {
    if (raw is Map<String, dynamic>) {
      return raw;
    }
    if (raw is Map) {
      return Map<String, dynamic>.from(raw);
    }
    if (raw is List) {
      final values = raw
          .map((item) {
            if (item is Map || item is List) {
              return item.toString();
            }
            return item?.toString() ?? '';
          })
          .where((item) => item.trim().isNotEmpty)
          .toList();
      if (values.isEmpty) {
        return const {};
      }
      return {'details': values.join('، ')};
    }
    if (raw == null) {
      return const {};
    }
    final text = raw.toString().trim();
    if (text.isEmpty) {
      return const {};
    }
    return {'details': text};
  }
}

class LogsSummaryEntity {
  const LogsSummaryEntity({
    required this.totalLogs,
    required this.usersCount,
    required this.createCount,
    required this.updateCount,
    required this.deleteCount,
  });

  final int totalLogs;
  final int usersCount;
  final int createCount;
  final int updateCount;
  final int deleteCount;

  factory LogsSummaryEntity.fromJson(Map<String, dynamic> json) {
    return LogsSummaryEntity(
      totalLogs: (json['total_logs'] as num?)?.toInt() ?? 0,
      usersCount: (json['users_count'] as num?)?.toInt() ?? 0,
      createCount: (json['create_count'] as num?)?.toInt() ?? 0,
      updateCount: (json['update_count'] as num?)?.toInt() ?? 0,
      deleteCount: (json['delete_count'] as num?)?.toInt() ?? 0,
    );
  }
}

class LogsFiltersEntity {
  const LogsFiltersEntity({
    required this.users,
    required this.actions,
    required this.entities,
  });

  final List<ManagedUserEntity> users;
  final List<SimpleOptionEntity> actions;
  final List<SimpleOptionEntity> entities;

  factory LogsFiltersEntity.fromJson(Map<String, dynamic> json) {
    return LogsFiltersEntity(
      users: ((json['users'] as List?) ?? const [])
          .map(
            (item) => ManagedUserEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
      actions: ((json['actions'] as List?) ?? const [])
          .map(
            (item) => SimpleOptionEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
      entities: ((json['entities'] as List?) ?? const [])
          .map(
            (item) => SimpleOptionEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList(),
    );
  }
}

class LogsListResult {
  const LogsListResult({
    required this.items,
    required this.page,
    required this.lastPage,
    required this.total,
    required this.summary,
    required this.filters,
  });

  final List<AuditLogEntity> items;
  final int page;
  final int lastPage;
  final int total;
  final LogsSummaryEntity summary;
  final LogsFiltersEntity filters;
}

class ReportFilters {
  const ReportFilters({
    required this.dateFrom,
    required this.dateTo,
    required this.userId,
    required this.clientId,
    required this.supplierId,
  });

  final String dateFrom;
  final String dateTo;
  final int userId;
  final int clientId;
  final int supplierId;

  factory ReportFilters.fromJson(Map<String, dynamic> json) {
    return ReportFilters(
      dateFrom: json['date_from']?.toString() ?? '',
      dateTo: json['date_to']?.toString() ?? '',
      userId: (json['user_id'] as num?)?.toInt() ?? 0,
      clientId: (json['client_id'] as num?)?.toInt() ?? 0,
      supplierId: (json['supplier_id'] as num?)?.toInt() ?? 0,
    );
  }
}

class ReportStatGroup {
  const ReportStatGroup({
    required this.primary,
    required this.secondary,
    required this.tertiary,
    required this.quaternary,
  });

  final double primary;
  final double secondary;
  final double tertiary;
  final double quaternary;
}

class ReportRankItem {
  const ReportRankItem({
    required this.name,
    required this.primaryValue,
    required this.primaryLabel,
    required this.secondaryValue,
    required this.secondaryLabel,
  });

  final String name;
  final double primaryValue;
  final String primaryLabel;
  final double secondaryValue;
  final String secondaryLabel;

  factory ReportRankItem.fromJson(Map<String, dynamic> json) {
    return ReportRankItem(
      name: json['name']?.toString() ?? '',
      primaryValue: (json['primary_value'] as num?)?.toDouble() ?? 0,
      primaryLabel: json['primary_label']?.toString() ?? '',
      secondaryValue: (json['secondary_value'] as num?)?.toDouble() ?? 0,
      secondaryLabel: json['secondary_label']?.toString() ?? '',
    );
  }
}

class ReportsOverviewEntity {
  const ReportsOverviewEntity({
    required this.filters,
    required this.sales,
    required this.purchases,
    required this.expenses,
    required this.clients,
    required this.suppliers,
    required this.products,
    required this.topClients,
    required this.topSuppliers,
    required this.topProducts,
  });

  final ReportFilters filters;
  final Map<String, double> sales;
  final Map<String, double> purchases;
  final Map<String, double> expenses;
  final Map<String, double> clients;
  final Map<String, double> suppliers;
  final Map<String, double> products;
  final List<ReportRankItem> topClients;
  final List<ReportRankItem> topSuppliers;
  final List<ReportRankItem> topProducts;

  factory ReportsOverviewEntity.fromJson(Map<String, dynamic> json) {
    Map<String, double> toDoubleMap(String key) {
      final map = Map<String, dynamic>.from(json[key] as Map? ?? const {});
      return {
        for (final entry in map.entries)
          entry.key:
              (entry.value as num?)?.toDouble() ??
              double.tryParse(entry.value.toString()) ??
              0,
      };
    }

    return ReportsOverviewEntity(
      filters: ReportFilters.fromJson(
        Map<String, dynamic>.from(json['filters'] as Map? ?? const {}),
      ),
      sales: toDoubleMap('sales'),
      purchases: toDoubleMap('purchases'),
      expenses: toDoubleMap('expenses'),
      clients: toDoubleMap('clients'),
      suppliers: toDoubleMap('suppliers'),
      products: toDoubleMap('products'),
      topClients: ((json['top_clients'] as List?) ?? const [])
          .map(
            (item) =>
                ReportRankItem.fromJson(Map<String, dynamic>.from(item as Map)),
          )
          .toList(),
      topSuppliers: ((json['top_suppliers'] as List?) ?? const [])
          .map(
            (item) =>
                ReportRankItem.fromJson(Map<String, dynamic>.from(item as Map)),
          )
          .toList(),
      topProducts: ((json['top_products'] as List?) ?? const [])
          .map(
            (item) =>
                ReportRankItem.fromJson(Map<String, dynamic>.from(item as Map)),
          )
          .toList(),
    );
  }
}

class PaginatedList<T> {
  const PaginatedList({
    required this.items,
    required this.page,
    required this.lastPage,
    required this.total,
  });

  final List<T> items;
  final int page;
  final int lastPage;
  final int total;
}
