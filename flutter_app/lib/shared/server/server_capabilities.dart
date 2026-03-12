import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/auth/auth_controller.dart';
import '../network/api_client.dart';

enum ServerFeature {
  suppliers,
  expenses,
  employees,
  settings,
  logs,
  reports,
  chat,
  productCodes,
  invoicePrint,
}

class ServerCapabilities {
  const ServerCapabilities({
    required this.supported,
    this.serverOutdated = false,
  });

  final Set<ServerFeature> supported;
  final bool serverOutdated;

  bool supports(ServerFeature feature) => supported.contains(feature);

  static const Set<ServerFeature> _allFeatures = {
    ServerFeature.suppliers,
    ServerFeature.expenses,
    ServerFeature.employees,
    ServerFeature.settings,
    ServerFeature.logs,
    ServerFeature.reports,
    ServerFeature.chat,
    ServerFeature.productCodes,
    ServerFeature.invoicePrint,
  };

  factory ServerCapabilities.all() {
    return const ServerCapabilities(supported: _allFeatures);
  }
}

final serverCapabilitiesProvider = FutureProvider<ServerCapabilities>((ref) async {
  final session = ref.watch(authControllerProvider);
  if (session.user == null) {
    return ServerCapabilities.all();
  }

  final apiClient = ref.watch(apiClientProvider);
  final supported = <ServerFeature>{};

  final suppliersSupported = await _probeRoute(
    apiClient,
    '/suppliers',
    queryParameters: const {'page': 1, 'per_page': 1},
  );
  final expensesSupported = await _probeRoute(
    apiClient,
    '/expenses',
    queryParameters: const {'page': 1, 'per_page': 1},
  );
  final employeesSupported = await _probeRoute(
    apiClient,
    '/employees',
    queryParameters: const {'page': 1, 'per_page': 1},
  );
  final settingsSupported = await _probeRoute(apiClient, '/settings');
  final logsSupported = await _probeRoute(
    apiClient,
    '/logs',
    queryParameters: const {'page': 1, 'per_page': 1},
  );
  final reportsSupported = await _probeRoute(apiClient, '/reports/overview');
  final chatSupported = await _probeRoute(apiClient, '/chat');

  if (suppliersSupported) {
    supported.add(ServerFeature.suppliers);
  }
  if (expensesSupported) {
    supported.add(ServerFeature.expenses);
  }
  if (employeesSupported) {
    supported.add(ServerFeature.employees);
  }
  if (settingsSupported) {
    supported.add(ServerFeature.settings);
  }
  if (logsSupported) {
    supported.add(ServerFeature.logs);
  }
  if (reportsSupported) {
    supported.add(ServerFeature.reports);
  }
  if (chatSupported) {
    supported.add(ServerFeature.chat);
  }

  final serverOutdated = !suppliersSupported ||
      !expensesSupported ||
      !employeesSupported ||
      !settingsSupported ||
      !logsSupported ||
      !reportsSupported ||
      !chatSupported;

  if (!serverOutdated) {
    supported.add(ServerFeature.productCodes);
    supported.add(ServerFeature.invoicePrint);
  }

  return ServerCapabilities(
    supported: supported,
    serverOutdated: serverOutdated,
  );
});

Future<bool> _probeRoute(
  ApiClient apiClient,
  String path, {
  Map<String, dynamic>? queryParameters,
}) async {
  try {
    await apiClient.getData(path, queryParameters: queryParameters);
    return true;
  } on ApiException catch (error) {
    if (error.isRouteMissing) {
      return false;
    }

    // If the route exists but access depends on permissions or connectivity,
    // don't hide it permanently from the UI.
    if (error.statusCode == 401 ||
        error.statusCode == 403 ||
        error.isNetworkError) {
      return true;
    }

    return true;
  } catch (_) {
    return true;
  }
}
