import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:open_filex/open_filex.dart';
import 'package:path_provider/path_provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../shared/config/app_config.dart';
import '../../../shared/update/app_update_controller.dart';
import '../../../shared/update/app_update_models.dart';

class ForceUpdatePage extends ConsumerStatefulWidget {
  const ForceUpdatePage({super.key});

  @override
  ConsumerState<ForceUpdatePage> createState() => _ForceUpdatePageState();
}

class _ForceUpdatePageState extends ConsumerState<ForceUpdatePage> {
  bool _isDownloading = false;
  double _downloadProgress = 0;
  String? _statusMessage;

  @override
  Widget build(BuildContext context) {
    final state = ref.watch(appUpdateControllerProvider);
    final info = state.info;

    return Scaffold(
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(22),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      const Icon(
                        Icons.system_update_rounded,
                        size: 56,
                        color: Color(0xFF0F766E),
                      ),
                      const SizedBox(height: 14),
                      const Text(
                        'تحديث مطلوب',
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontSize: 24,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 10),
                      Text(
                        _messageFromState(state, info),
                        textAlign: TextAlign.center,
                        style: const TextStyle(
                          fontSize: 15,
                          color: Color(0xFF475569),
                        ),
                      ),
                      if ((info?.releaseNotes ?? '').trim().isNotEmpty) ...[
                        const SizedBox(height: 16),
                        Container(
                          padding: const EdgeInsets.all(12),
                          decoration: BoxDecoration(
                            color: const Color(0xFFF1F5F9),
                            borderRadius: BorderRadius.circular(12),
                          ),
                          child: Text(
                            info!.releaseNotes.trim(),
                            textAlign: TextAlign.start,
                            style: const TextStyle(fontSize: 13),
                          ),
                        ),
                      ],
                      if (_isDownloading ||
                          (_statusMessage ?? '').isNotEmpty) ...[
                        const SizedBox(height: 14),
                        Container(
                          padding: const EdgeInsets.all(12),
                          decoration: BoxDecoration(
                            color: const Color(0xFFF8FAFC),
                            borderRadius: BorderRadius.circular(12),
                          ),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.stretch,
                            children: [
                              if (_isDownloading) ...[
                                LinearProgressIndicator(
                                  value: _downloadProgress,
                                ),
                                const SizedBox(height: 8),
                                Text(
                                  'جاري تنزيل التحديث... ${(100 * _downloadProgress).toStringAsFixed(0)}%',
                                  textAlign: TextAlign.center,
                                ),
                              ],
                              if ((_statusMessage ?? '').isNotEmpty)
                                Text(
                                  _statusMessage!,
                                  textAlign: TextAlign.center,
                                  style: const TextStyle(
                                    fontSize: 13,
                                    color: Color(0xFF334155),
                                  ),
                                ),
                            ],
                          ),
                        ),
                      ],
                      const SizedBox(height: 18),
                      FilledButton.icon(
                        onPressed: _isDownloading
                            ? null
                            : () => _startUpdateFlow(info),
                        icon: const Icon(Icons.download_rounded),
                        label: Text(
                          _isDownloading ? 'جاري التحميل...' : 'تحميل التحديث',
                        ),
                      ),
                      const SizedBox(height: 10),
                      OutlinedButton.icon(
                        onPressed: () => ref
                            .read(appUpdateControllerProvider.notifier)
                            .checkNow(force: true),
                        icon: const Icon(Icons.refresh_rounded),
                        label: const Text('إعادة الفحص'),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }

  String _messageFromState(AppUpdateState state, AppUpdateInfo? info) {
    if (state.status == AppUpdateStatus.failed) {
      return state.errorMessage ?? 'تعذر التحقق من الإصدار.';
    }

    final latest = info?.latestVersion.trim() ?? '';
    if (latest.isNotEmpty) {
      return 'للاستمرار في استخدام التطبيق يجب التحديث إلى الإصدار $latest أو أحدث.';
    }
    return 'للاستمرار في استخدام التطبيق يجب تثبيت النسخة الأحدث.';
  }

  Future<void> _startUpdateFlow(AppUpdateInfo? info) async {
    final url = (info?.downloadUrl.trim().isNotEmpty ?? false)
        ? info!.downloadUrl.trim()
        : AppConfig.updateFallbackUrl;

    final uri = Uri.tryParse(url);
    if (uri == null) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('رابط التحديث غير صالح.')));
      return;
    }

    if (!Platform.isAndroid) {
      await _openUpdateUrl(uri);
      return;
    }

    await _downloadAndTriggerInstall(uri, info);
  }

  Future<void> _downloadAndTriggerInstall(Uri uri, AppUpdateInfo? info) async {
    setState(() {
      _isDownloading = true;
      _downloadProgress = 0;
      _statusMessage = null;
    });

    try {
      final tempDir = await getTemporaryDirectory();
      final fileName = _buildApkName(info);
      final filePath = '${tempDir.path}/$fileName';
      final file = File(filePath);
      if (await file.exists()) {
        await file.delete();
      }

      final dio = Dio(
        BaseOptions(
          connectTimeout: const Duration(seconds: 30),
          receiveTimeout: const Duration(minutes: 10),
          sendTimeout: const Duration(minutes: 2),
          followRedirects: true,
          maxRedirects: 5,
        ),
      );

      await dio.downloadUri(
        uri,
        filePath,
        deleteOnError: true,
        onReceiveProgress: (received, total) {
          if (!mounted || total <= 0) {
            return;
          }
          setState(() {
            _downloadProgress = (received / total).clamp(0, 1);
          });
        },
      );

      if (!mounted) {
        return;
      }
      setState(() {
        _isDownloading = false;
        _statusMessage = 'تم تنزيل التحديث. يتم فتح التثبيت الآن...';
      });

      final result = await OpenFilex.open(
        filePath,
        type: 'application/vnd.android.package-archive',
      );
      if (!mounted) {
        return;
      }

      if (result.type != ResultType.done) {
        setState(() {
          _statusMessage =
              'تم تنزيل التحديث ولكن تعذر فتح شاشة التثبيت تلقائيًا.';
        });
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text('افتح الملف يدويًا للتثبيت. (${result.message})'),
          ),
        );
      }
    } on DioException catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _isDownloading = false;
        _statusMessage = 'فشل تنزيل التحديث: ${_dioErrorMessage(error)}';
      });
      await _openUpdateUrl(uri);
    } catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _isDownloading = false;
        _statusMessage = 'حدث خطأ غير متوقع أثناء التحديث.';
      });
      await _openUpdateUrl(uri);
    }
  }

  String _buildApkName(AppUpdateInfo? info) {
    final version = (info?.latestVersion ?? '').replaceAll(
      RegExp(r'[^0-9A-Za-z._-]'),
      '_',
    );
    if (version.isNotEmpty) {
      return 'elhadary_fin_$version.apk';
    }
    return 'elhadary_fin_${DateTime.now().millisecondsSinceEpoch}.apk';
  }

  String _dioErrorMessage(DioException error) {
    final status = error.response?.statusCode;
    if (status != null) {
      return 'HTTP $status';
    }
    return error.message ?? 'تعذر الاتصال بالخادم.';
  }

  Future<void> _openUpdateUrl(Uri uri) async {
    final opened = await launchUrl(uri, mode: LaunchMode.externalApplication);
    if (!opened) {
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('تعذر فتح رابط التحديث.')));
    }
  }
}
