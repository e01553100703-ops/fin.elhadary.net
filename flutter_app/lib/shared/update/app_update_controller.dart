import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../network/api_client.dart';
import 'app_update_models.dart';
import 'app_update_repository.dart';

final appUpdateControllerProvider =
    NotifierProvider<AppUpdateController, AppUpdateState>(
      AppUpdateController.new,
    );

class AppUpdateController extends Notifier<AppUpdateState> {
  bool _checked = false;

  AppUpdateRepository get _repository => ref.read(appUpdateRepositoryProvider);

  @override
  AppUpdateState build() {
    if (!_checked) {
      Future.microtask(checkNow);
    }
    return const AppUpdateState(status: AppUpdateStatus.idle);
  }

  Future<void> checkNow({bool force = false}) async {
    if (_checked && !force) {
      return;
    }
    _checked = true;
    state = state.copyWith(status: AppUpdateStatus.checking, clearError: true);

    try {
      final info = await _repository.fetch();
      if (info == null || !info.hasRelease || !info.updateRequired) {
        state = state.copyWith(
          status: AppUpdateStatus.ready,
          info: info,
          clearError: true,
        );
        return;
      }
      state = AppUpdateState(status: AppUpdateStatus.required, info: info);
    } on ApiException catch (error) {
      if (error.isNetworkError) {
        state = state.copyWith(status: AppUpdateStatus.ready, clearError: true);
        return;
      }
      state = state.copyWith(
        status: AppUpdateStatus.failed,
        errorMessage: error.message,
      );
    } catch (error) {
      state = state.copyWith(
        status: AppUpdateStatus.failed,
        errorMessage: error.toString(),
      );
    }
  }
}
