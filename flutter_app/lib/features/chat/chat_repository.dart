import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final chatRepositoryProvider = Provider<ChatRepository>((ref) {
  return ChatRepository(ref.watch(apiClientProvider));
});

class ChatRepository {
  const ChatRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<ChatOverviewEntity> fetchMessages({
    int afterId = 0,
    int limit = 60,
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData(
            '/chat',
            queryParameters: {'after_id': afterId, 'limit': limit},
          )
          as Map,
    );
    return ChatOverviewEntity.fromJson(data);
  }

  Future<ChatMessageEntity> sendMessage(String message) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/chat', {'message': message}) as Map,
    );
    return ChatMessageEntity.fromJson(data);
  }
}
