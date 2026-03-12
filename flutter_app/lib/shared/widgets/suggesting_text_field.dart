import 'package:flutter/material.dart';

class SuggestingTextField<T extends Object> extends StatelessWidget {
  const SuggestingTextField({
    super.key,
    required this.controller,
    required this.labelText,
    required this.options,
    required this.displayStringForOption,
    this.hintText,
    this.onSelected,
    this.onChanged,
    this.validator,
  });

  final TextEditingController controller;
  final String labelText;
  final String? hintText;
  final List<T> options;
  final String Function(T) displayStringForOption;
  final ValueChanged<T>? onSelected;
  final ValueChanged<String>? onChanged;
  final String? Function(String?)? validator;

  @override
  Widget build(BuildContext context) {
    return RawAutocomplete<T>(
      textEditingController: controller,
      displayStringForOption: displayStringForOption,
      optionsBuilder: (value) {
        final query = value.text.trim().toLowerCase();
        if (options.isEmpty) {
          return Iterable<T>.empty();
        }
        if (query.isEmpty) {
          return options.take(8);
        }
        return options.where((item) {
          final label = displayStringForOption(item).trim().toLowerCase();
          return label.contains(query);
        }).take(8);
      },
      onSelected: onSelected,
      fieldViewBuilder:
          (context, textController, focusNode, onFieldSubmitted) {
            return TextFormField(
              controller: textController,
              focusNode: focusNode,
              validator: validator,
              onChanged: onChanged,
              decoration: InputDecoration(
                labelText: labelText,
                hintText: hintText,
                suffixIcon: options.isEmpty
                    ? const Icon(Icons.edit_rounded)
                    : const Icon(Icons.arrow_drop_down_rounded),
              ),
            );
          },
      optionsViewBuilder: (context, onSelected, options) {
        final entries = options.toList(growable: false);
        if (entries.isEmpty) {
          return const SizedBox.shrink();
        }

        return Align(
          alignment: Alignment.topRight,
          child: Material(
            elevation: 8,
            borderRadius: BorderRadius.circular(18),
            child: ConstrainedBox(
              constraints: const BoxConstraints(
                maxWidth: 520,
                maxHeight: 240,
                minWidth: 260,
              ),
              child: ListView.separated(
                padding: const EdgeInsets.symmetric(vertical: 8),
                shrinkWrap: true,
                itemCount: entries.length,
                separatorBuilder: (_, _) => const Divider(height: 1),
                itemBuilder: (context, index) {
                  final item = entries[index];
                  return ListTile(
                    dense: true,
                    title: Text(displayStringForOption(item)),
                    onTap: () => onSelected(item),
                  );
                },
              ),
            ),
          ),
        );
      },
    );
  }
}
