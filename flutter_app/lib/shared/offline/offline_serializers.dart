import '../models/entities.dart';

Map<String, dynamic> clientEntityToJson(ClientEntity item) {
  return {
    'id': item.id,
    'name': item.name,
    'phone': item.phone,
    'email': item.email,
    'address': item.address,
    'notes': item.notes,
    'total_sales': item.totalSales,
    'total_paid_sales': item.totalPaidSales,
    'outstanding': item.outstanding,
  };
}

Map<String, dynamic> productEntityToJson(ProductEntity item) {
  return {
    'id': item.id,
    'name': item.name,
    'sku': item.sku,
    'unit_price': item.unitPrice,
    'quantity': item.quantity,
    'low_stock_threshold': item.lowStockThreshold,
    'category': {'id': item.categoryId, 'name': item.categoryName},
    'warehouse': {'id': item.warehouseId, 'name': item.warehouseName},
  };
}

Map<String, dynamic> cashAccountEntityToJson(CashAccountEntity item) {
  return {
    'id': item.id,
    'name': item.name,
    'manager_id': item.managerId,
    'manager_name': item.managerName,
    'opening_balance': item.openingBalance,
    'balance': item.balance,
    'transactions_total': item.transactionsTotal,
    'created_at': item.createdAt,
    'updated_at': item.updatedAt,
  };
}

Map<String, dynamic> dashboardDataToJson(DashboardData item) {
  return {
    'role': item.role,
    'cards': item.cards,
    'company_name': item.companyName,
  };
}
