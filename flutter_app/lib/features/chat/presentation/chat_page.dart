import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../chat_repository.dart';

class ChatPage extends ConsumerStatefulWidget {
  const ChatPage({super.key});

  @override
  ConsumerState<ChatPage> createState() => _ChatPageState();
}

class _ChatPageState extends ConsumerState<ChatPage> {
  final _messageController = TextEditingController();
  final _scrollController = ScrollController();

  ChatOverviewEntity? _overview;
  Object? _error;
  bool _loading = true;
  bool _sending = false;
  Timer? _pollTimer;

  @override
  void initState() {
    super.initState();
    _load();
    _pollTimer = Timer.periodic(
      const Duration(seconds: 15),
      (_) => _load(silent: true),
    );
  }

  @override
  void dispose() {
    _pollTimer?.cancel();
    _messageController.dispose();
    _scrollController.dispose();
    super.dispose();
  }

  Future<void> _load({bool silent = false}) async {
    if (!silent && mounted) {
      setState(() {
        _loading = true;
        _error = null;
      });
    }

    try {
      final overview = await ref.read(chatRepositoryProvider).fetchMessages();
      if (!mounted) {
        return;
      }
      setState(() {
        _overview = overview;
        _loading = false;
        _error = null;
      });
      if (!silent || overview.items.length <= 3) {
        _scrollToBottom();
      }
    } catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _loading = false;
        _error = error;
      });
    }
  }

  void _scrollToBottom() {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!_scrollController.hasClients) {
        return;
      }
      _scrollController.animateTo(
        _scrollController.position.maxScrollExtent,
        duration: const Duration(milliseconds: 250),
        curve: Curves.easeOut,
      );
    });
  }

  Future<void> _sendMessage() async {
    final message = _messageController.text.trim();
    if (message.isEmpty || _sending) {
      return;
    }

    setState(() {
      _sending = true;
    });
    try {
      final sentMessage = await ref
          .read(chatRepositoryProvider)
          .sendMessage(message);
      if (!mounted) {
        return;
      }
      _messageController.clear();
      setState(() {
        final current = _overview;
        if (current != null) {
          _overview = ChatOverviewEntity(
            currentUser: current.currentUser,
            totalMessages: current.totalMessages + 1,
            lastMessageAt: sentMessage.createdAt,
            items: [...current.items, sentMessage],
          );
        }
        _sending = false;
      });
      _scrollToBottom();
    } catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _sending = false;
      });
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(error.toString())));
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_loading && _overview == null) {
      return const LoadingView(label: 'جاري تحميل الدردشة...');
    }
    if (_error != null && _overview == null) {
      return ErrorView(message: _error.toString(), onRetry: _load);
    }

    final overview = _overview!;
    final mineCount = overview.items
        .where((message) => message.userId == overview.currentUser.id)
        .length;
    final contributionRatio = overview.items.isEmpty
        ? 0.0
        : (mineCount / overview.items.length).clamp(0.0, 1.0).toDouble();

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        controller: _scrollController,
        padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
        children: [
          PageIntroCard(
            title: 'الدردشة الداخلية',
            subtitle:
                'مراسلة سريعة بين مستخدمي النظام لمتابعة العمليات اليومية.',
            icon: Icons.forum_rounded,
            startColor: const Color(0xFF243B53),
            endColor: const Color(0xFF486581),
            stats: [
              IntroStat('الرسائل', formatCompactNumber(overview.totalMessages)),
              IntroStat(
                'آخر تحديث',
                overview.lastMessageAt.isEmpty ? '—' : overview.lastMessageAt,
              ),
            ],
          ),
          const SizedBox(height: 16),
          LayoutBuilder(
            builder: (context, constraints) {
              final compact = constraints.maxWidth < 760;
              final cardWidth = compact
                  ? constraints.maxWidth
                  : (constraints.maxWidth - 14) / 2;

              return Wrap(
                spacing: 14,
                runSpacing: 14,
                children: [
                  SizedBox(
                    width: cardWidth,
                    child: ProgressInsightCard(
                      title: 'مساهمة حسابك',
                      value: '${formatCompactNumber(mineCount)} رسالة',
                      subtitle:
                          'من إجمالي ${formatCompactNumber(overview.totalMessages)} رسالة في هذه القناة.',
                      progress: contributionRatio,
                      icon: Icons.person_rounded,
                      color: AppColors.brandPrimary,
                    ),
                  ),
                  SizedBox(
                    width: cardWidth,
                    child: SectionCard(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const SectionHeader(
                            title: 'ملخص المحادثة',
                            subtitle:
                                'القناة مشتركة بين جميع مستخدمي نفس قاعدة العميل وتُحدّث دوريًا.',
                          ),
                          const SizedBox(height: 12),
                          Wrap(
                            spacing: 10,
                            runSpacing: 10,
                            children: [
                              SoftBadge(
                                label: overview.currentUser.fullName,
                                color: AppColors.brandSecondary,
                              ),
                              SoftBadge(
                                label: _sending
                                    ? 'جارٍ الإرسال'
                                    : 'جاهز للإرسال',
                                color: _sending
                                    ? AppColors.warning
                                    : AppColors.success,
                              ),
                            ],
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              );
            },
          ),
          const SizedBox(height: 16),
          SectionCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const SectionHeader(
                  title: 'اكتب رسالة جديدة',
                  subtitle:
                      'شارك تحديثًا سريعًا أو تنبيهًا تشغيليًا مع الفريق.',
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: _messageController,
                  minLines: 2,
                  maxLines: 5,
                  decoration: const InputDecoration(
                    labelText: 'الرسالة',
                    hintText: 'شارك تحديثًا أو تنبيهًا سريعًا للفريق',
                  ),
                ),
                const SizedBox(height: 12),
                Row(
                  children: [
                    Expanded(
                      child: Text(
                        'كل المستخدمين داخل نفس قاعدة العميل يرون الرسائل هنا.',
                        style: Theme.of(context).textTheme.bodySmall?.copyWith(
                          color: AppColors.inkMuted,
                        ),
                      ),
                    ),
                    const SizedBox(width: 12),
                    FilledButton.icon(
                      onPressed: _sending ? null : _sendMessage,
                      icon: _sending
                          ? const SizedBox(
                              width: 18,
                              height: 18,
                              child: CircularProgressIndicator(strokeWidth: 2),
                            )
                          : const Icon(Icons.send_rounded),
                      label: const Text('إرسال'),
                    ),
                  ],
                ),
              ],
            ),
          ),
          const SizedBox(height: 16),
          if (overview.items.isEmpty)
            const SectionCard(
              child: EmptyView(
                message: 'لا توجد رسائل بعد. ابدأ أول رسالة للفريق.',
              ),
            )
          else
            for (final message in overview.items) ...[
              _MessageBubble(
                message: message,
                isMine: message.userId == overview.currentUser.id,
              ),
              const SizedBox(height: 12),
            ],
        ],
      ),
    );
  }
}

class _MessageBubble extends StatelessWidget {
  const _MessageBubble({required this.message, required this.isMine});

  final ChatMessageEntity message;
  final bool isMine;

  @override
  Widget build(BuildContext context) {
    final bubbleColor = isMine ? AppColors.brandPrimary : Colors.white;
    final textColor = isMine ? Colors.white : AppColors.ink;
    final accentColor = isMine ? Colors.white70 : AppColors.inkMuted;
    final roleColor = isMine ? Colors.white : AppColors.info;

    return Align(
      alignment: isMine ? Alignment.centerRight : Alignment.centerLeft,
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 540),
        child: Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: bubbleColor,
            borderRadius: BorderRadius.circular(24),
            boxShadow: AppShadows.card,
            border: isMine ? null : Border.all(color: AppColors.borderSoft),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text(
                      message.userName,
                      style: Theme.of(context).textTheme.titleSmall?.copyWith(
                        color: textColor,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ),
                  SoftBadge(
                    label: message.role == 'admin' ? 'مسؤول' : 'مستخدم',
                    color: roleColor,
                  ),
                ],
              ),
              const SizedBox(height: 10),
              Text(
                message.message,
                style: Theme.of(
                  context,
                ).textTheme.bodyLarge?.copyWith(color: textColor, height: 1.5),
              ),
              const SizedBox(height: 10),
              Text(
                '${message.createdAt} • ${message.username}',
                style: Theme.of(
                  context,
                ).textTheme.bodySmall?.copyWith(color: accentColor),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
