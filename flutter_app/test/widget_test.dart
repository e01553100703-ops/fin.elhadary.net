import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:flutter_app/app.dart';

void main() {
  testWidgets('renders app shell entry point', (WidgetTester tester) async {
    await tester.pumpWidget(const ProviderScope(child: FinApp()));
    await tester.pump();

    expect(find.text('ElHadary FIN'), findsOneWidget);
  });
}
