// Excerpt from the ApkXchange Flutter app (lib/main.dart): the USDC-on-Stellar
// API calls and screens. App-wide widgets (AppCard, money, Ph icons, etc.) live
// elsewhere in the app and are not included here.

// ---- ApiClient methods ----
  // USDC on Stellar (Buildathon, Nov 2026).
  Future<StellarSettings> stellarSettings() async {
    final data = await _get('/stellar/settings');
    final row = data['data'];
    return row is Map ? StellarSettings.fromJson(row) : const StellarSettings();
  }

  Future<Map<String, dynamic>> startStellarPayment(AppOrder order) =>
      _post('/stellar/payment/${order.id}', {});

  Future<Map<String, dynamic>> stellarPaymentStatus(AppOrder order) =>
      _getUncached('/stellar/payment/${order.id}');

  Future<StellarAddressCheck> checkStellarAddress(String address) async {
    final data = await _getUncached(
      '/wallet/stellar/check-address',
      query: {'address': address.trim()},
    );
    final row = data['data'];
    return row is Map
        ? StellarAddressCheck.fromJson(row)
        : const StellarAddressCheck(ok: false, reason: 'unavailable', message: 'Please try again.');
  }

  Future<Map<String, dynamic>> stellarCashOut({
    required double amountGhs,
    required String address,
    String? memo,
    required String pin,
    String? quoteId,
    required String idempotencyKey,
  }) async {
    final data = await _withTwoFactorCode((code) => _post('/wallet/stellar/cash-out', {
      'amount': money.amountText(amountGhs, 2),
      'wallet_address': address.trim(),
      if (memo != null && memo.trim().isNotEmpty) 'memo': memo.trim(),
      'wallet_pin': pin,
      'two_factor_code': ?code,
      'quote_id': ?quoteId,
      'idempotency_key': idempotencyKey,
    }));
    final row = data['data'];
    return row is Map<String, dynamic> ? row : data;
  }

// ---- Models and screens ----
class StellarSettings {
  const StellarSettings({
    this.payIn = false,
    this.withdrawals = false,
    this.cashOut = false,
    this.networkLabel = 'Stellar',
  });

  factory StellarSettings.fromJson(Map json) => StellarSettings(
    payIn: json['pay_in'] == true,
    withdrawals: json['withdrawals'] == true,
    cashOut: json['cash_out'] == true,
    networkLabel: json['network_label']?.toString() ?? 'Stellar',
  );

  final bool payIn;
  final bool withdrawals;
  final bool cashOut;
  final String networkLabel;
}

class StellarAddressCheck {
  const StellarAddressCheck({required this.ok, required this.reason, required this.message});

  factory StellarAddressCheck.fromJson(Map json) => StellarAddressCheck(
    ok: json['ok'] == true,
    reason: json['reason']?.toString() ?? 'unavailable',
    message: json['message']?.toString() ?? '',
  );

  final bool ok;
  final String reason;
  final String message;
}

/// Pay for a gift card with USDC on Stellar (Buildathon, Nov 2026): the
/// amount, address and the order's memo, a QR / wallet link, and a check
/// that finds the payment on its own.
class StellarPaymentScreen extends StatefulWidget {
  const StellarPaymentScreen({
    required this.product,
    required this.order,
    required this.payment,
    this.api,
    super.key,
  });

  final AppProduct product;
  final AppOrder order;
  final Map<String, dynamic> payment;
  final ApiClient? api;

  @override
  State<StellarPaymentScreen> createState() => _StellarPaymentScreenState();
}

class _StellarPaymentScreenState extends State<StellarPaymentScreen> {
  late final ApiClient _api = widget.api ?? ApiClient();
  late Map<String, dynamic> _payment = widget.payment;
  late AppOrder _order = orderFromPaymentPayload(widget.payment, widget.order);
  Timer? _timer;
  bool _checking = false;
  bool _done = false;

  @override
  void initState() {
    super.initState();
    _timer = Timer.periodic(const Duration(seconds: 6), (_) => _check());
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  String get _status => _payment['stellar_status']?.toString() ?? 'not_found';

  Future<void> _check({bool tapped = false}) async {
    if (_checking || _done || !mounted) return;
    setState(() => _checking = true);
    try {
      final result = await _api.stellarPaymentStatus(_order);
      if (!mounted) return;
      final refreshed = orderFromPaymentPayload(result, _order);
      setState(() {
        _payment = {..._payment, ...result};
        _order = refreshed;
      });
      if (refreshed.status == 2 && !_done) {
        _done = true;
        _timer?.cancel();
        await Navigator.of(context).pushReplacement(
          appMotionRoute<void>(
            transition: AppTransition.fadeScale,
            builder: (_) => BuyCompletedScreen(
              product: widget.product,
              order: refreshed,
              quantity: refreshed.quantity,
              paymentRail: 'stellar',
            ),
          ),
        );
      }
    } on ApiException catch (error) {
      if (mounted && tapped) setState(() => _payment = {..._payment, 'message': error.message});
    } catch (_) {
      // The timer tries again.
    } finally {
      if (mounted) setState(() => _checking = false);
    }
  }

  void _copy(String label, String value) {
    Clipboard.setData(ClipboardData(text: value));
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(content: Text('$label copied')));
  }

  @override
  Widget build(BuildContext context) {
    final amount = _payment['amount']?.toString() ?? '--';
    final address = (_payment['payment_address'] ?? _order.paymentAccount ?? '').toString();
    final memo = (_payment['memo'] ?? _order.paymentReference ?? '').toString();
    final link = _payment['wallet_link']?.toString() ?? '';
    final network = _payment['network_name']?.toString() ?? 'Stellar';
    final paid = _order.isPaid || _status == 'paid';
    final underpaid = _status == 'underpaid';
    final explorer = _payment['explorer_url']?.toString();

    return AppPage(
      title: 'Pay with USDC',
      showHelp: true,
      child: ListView(
        padding: const EdgeInsets.fromLTRB(AppSpace.gutter, 4, AppSpace.gutter, 32),
        children: [
          AppPanel(
            padding: const EdgeInsets.all(18),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text('Send Exactly', style: AppType.bodyMut, textAlign: TextAlign.center),
                const SizedBox(height: 4),
                Text(
                  '$amount USDC',
                  key: const ValueKey('stellar-amount'),
                  textAlign: TextAlign.center,
                  style: AppType.monoStyle(size: 28, weight: FontWeight.w700),
                ),
                const SizedBox(height: 2),
                Text('on $network', style: AppType.bodyMut, textAlign: TextAlign.center),
                if (link.isNotEmpty && !paid) ...[
                  const SizedBox(height: 16),
                  Center(
                    child: Container(
                      padding: const EdgeInsets.all(10),
                      // A QR code needs a white quiet zone in both themes.
                      decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(18)),
                      child: QrImageView(
                        key: const ValueKey('stellar-pay-qr'),
                        data: link,
                        semanticsLabel: 'Stellar payment of $amount USDC',
                        version: QrVersions.auto,
                        size: 176,
                        padding: EdgeInsets.zero,
                        eyeStyle: const QrEyeStyle(color: Color(0xFF101216)),
                        dataModuleStyle: const QrDataModuleStyle(color: Color(0xFF101216)),
                      ),
                    ),
                  ),
                  const SizedBox(height: 8),
                  Text('Scan with LOBSTR, Freighter or another Stellar wallet', style: AppType.fine, textAlign: TextAlign.center),
                ],
              ],
            ),
          ),
          const SizedBox(height: 14),
          AppPanel(
            clip: true,
            child: Column(
              children: [
                _StellarCopyRow(label: 'Address', value: address, onCopy: () => _copy('Address', address)),
                const AppRowDivider(indent: 14),
                _StellarCopyRow(label: 'Memo', value: memo, emphasise: true, onCopy: () => _copy('Memo', memo)),
              ],
            ),
          ),
          const SizedBox(height: 12),
          if (paid)
            InlineNotice(
              success: true,
              message: _order.status == 2
                  ? 'Payment received on Stellar.'
                  : 'Payment received on Stellar. Your gift card is being prepared.',
            )
          else if (underpaid)
            InlineNotice(message: _payment['message']?.toString() ?? 'The payment is less than the amount due. Please contact Support.')
          else
            Container(
              key: const ValueKey('stellar-memo-reminder'),
              padding: const EdgeInsets.fromLTRB(12, 12, 14, 12),
              decoration: BoxDecoration(
                color: AppTokens.warnSoft,
                borderRadius: AppRadii.rRow,
                border: Border.all(color: AppTokens.warnLine),
              ),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Icon(PhosphorIconsRegular.warning, size: 18, color: AppTokens.warnInk),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Text(
                      'Include the memo $memo, or we cannot match your payment. This page updates on its own once it arrives.',
                      style: AppType.sansStyle(size: 14, weight: 500).copyWith(color: AppTokens.warnInk),
                    ),
                  ),
                ],
              ),
            ),
          const SizedBox(height: 16),
          if (!paid && link.isNotEmpty)
            AppPrimaryButton(
              label: 'Open in Stellar Wallet',
              showArrow: false,
              onPressed: () => _openExternalUrl(link),
            ),
          const SizedBox(height: 10),
          if (!paid)
            OutlinedButton.icon(
              key: const ValueKey('stellar-check-now'),
              onPressed: _checking ? null : () => _check(tapped: true),
              icon: _checking
                  ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
                  : const Icon(PhosphorIconsRegular.arrowsClockwise),
              label: const Text('I Have Paid, Check Now'),
            ),
          if (explorer != null && explorer.isNotEmpty) ...[
            const SizedBox(height: 10),
            TextButton.icon(
              onPressed: () => _openExternalUrl(explorer),
              icon: const Icon(PhosphorIconsRegular.arrowSquareOut),
              label: const Text('View on Stellar'),
            ),
          ],
        ],
      ),
    );
  }
}

class _StellarCopyRow extends StatelessWidget {
  const _StellarCopyRow({required this.label, required this.value, required this.onCopy, this.emphasise = false});

  final String label;
  final String value;
  final VoidCallback onCopy;
  final bool emphasise;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 6, 12),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(label, style: AppType.label),
                const SizedBox(height: 4),
                Text(
                  value,
                  style: AppType.monoStyle(size: emphasise ? 16 : 13, weight: emphasise ? FontWeight.w700 : FontWeight.w400)
                      .copyWith(color: emphasise ? AppTokens.accInk : AppTokens.ink),
                ),
              ],
            ),
          ),
          IconButton(
            tooltip: 'Copy $label',
            onPressed: onCopy,
            icon: Icon(PhosphorIconsRegular.copy, color: AppTokens.accInk),
          ),
        ],
      ),
    );
  }
}

/// Cedis → USDC on Stellar (Buildathon, Nov 2026): the cedi wallet as the
/// second layer. Converts at the published rate, then sends the USDC to a
/// Stellar address. The address is checked before any money moves.
class StellarCashOutSheet extends StatefulWidget {
  const StellarCashOutSheet({
    required this.onCompleted,
    this.networkLabel = 'Stellar',
    this.api,
    super.key,
  });

  final Future<void> Function() onCompleted;
  final String networkLabel;
  final ApiClient? api;

  @override
  State<StellarCashOutSheet> createState() => _StellarCashOutSheetState();
}

class _StellarCashOutSheetState extends State<StellarCashOutSheet> {
  late final ApiClient _api = widget.api ?? ApiClient();
  final _amount = TextEditingController();
  final _address = TextEditingController();
  final _memo = TextEditingController();
  final _pin = TextEditingController();
  final _key = 'stellar-cash-out-${DateTime.now().microsecondsSinceEpoch}';
  bool _busy = false;
  String? _notice;
  Map<String, dynamic>? _done;

  @override
  void dispose() {
    _amount.dispose();
    _address.dispose();
    _memo.dispose();
    _pin.dispose();
    super.dispose();
  }

  double get _rate => _walletUsdtToGhsRate();

  double? get _usdc {
    final ghs = double.tryParse(_amount.text.trim());
    if (ghs == null || ghs <= 0 || _rate <= 0) return null;
    return ghs / _rate;
  }

  Future<void> _submit() async {
    final ghs = double.tryParse(_amount.text.trim());
    final address = _address.text.trim();
    if (ghs == null || ghs <= 0) return setState(() => _notice = 'Enter how many cedis to send.');
    if (ghs > _walletGhsAvailable()) return setState(() => _notice = 'That is more than your cedi balance.');
    if (!stellarNetwork.isValid(address)) {
      return setState(() => _notice = 'Enter a valid Stellar address. ${stellarNetwork.addressHint}');
    }
    if (utf8.encode(_memo.text.trim()).length > 28) {
      return setState(() => _notice = 'A Stellar memo is at most 28 characters.');
    }
    if (_pin.text.trim().isEmpty) return setState(() => _notice = 'Enter your wallet PIN to confirm.');

    setState(() {
      _busy = true;
      _notice = null;
    });
    try {
      final check = await _api.checkStellarAddress(address);
      if (!check.ok) {
        if (mounted) setState(() => _notice = check.message);
        return;
      }
      final quote = _walletUsdtGhsQuoteId();
      final result = await _api.stellarCashOut(
        amountGhs: ghs,
        address: address,
        memo: _memo.text,
        pin: _pin.text.trim(),
        quoteId: quote.isEmpty ? null : quote,
        idempotencyKey: _key,
      );
      _pin.clear();
      await widget.onCompleted();
      if (mounted) setState(() => _done = result);
    } on ApiException catch (error) {
      if (mounted) setState(() => _notice = error.message);
    } on SocketException {
      if (mounted) setState(() => _notice = _connectionUnavailableMessage);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final done = _done;
    return Padding(
      padding: EdgeInsets.fromLTRB(20, 0, 20, MediaQuery.viewInsetsOf(context).bottom + 22),
      child: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: done != null
              ? [
                  Icon(PhosphorIconsFill.checkCircle, color: AppTokens.ok, size: 48),
                  const SizedBox(height: 10),
                  Text('USDC on Its Way', textAlign: TextAlign.center, style: AppType.sansStyle(size: 22, weight: 800)),
                  const SizedBox(height: 8),
                  Text(
                    '${_formatMoney(_amountFromJson(done['usdc_amount']) ?? 0)} USDC from GH₵${_formatMoney(_amountFromJson(done['ghs_amount']) ?? 0)}, going to your Stellar wallet. You can follow it in Withdrawal history.',
                    textAlign: TextAlign.center,
                    style: AppType.bodyMut,
                  ),
                  const SizedBox(height: 18),
                  AppPrimaryButton(label: 'Done', showArrow: false, onPressed: () => Navigator.of(context).pop()),
                ]
              : [
                  Text('Cedis to USDC on Stellar', style: AppType.sansStyle(size: 22, weight: 800)),
                  const SizedBox(height: 4),
                  Text(
                    'Your cedis are converted to USDC at today\'s rate and sent to your ${widget.networkLabel} wallet.',
                    style: AppType.bodyMut,
                  ),
                  const SizedBox(height: 16),
                  SheetInput(
                    key: const ValueKey('stellar-cash-out-amount'),
                    icon: PhosphorIconsRegular.money,
                    hint: 'Amount in cedis (balance ${_ghsAmountText(_walletGhsAvailable())})',
                    controller: _amount,
                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                    onChanged: (_) => setState(() {}),
                  ),
                  if (_usdc != null) ...[
                    const SizedBox(height: 8),
                    Text(
                      'You get about ${_formatMoney(_usdc!)} USDC · 1 USDC = GH₵${_formatMoney(_rate)}',
                      key: const ValueKey('stellar-cash-out-estimate'),
                      style: AppType.sansStyle(size: 14, weight: 600).copyWith(color: AppTokens.accInk),
                    ),
                  ],
                  const SizedBox(height: 12),
                  SheetInput(
                    key: const ValueKey('stellar-cash-out-address'),
                    icon: PhosphorIconsRegular.wallet,
                    hint: 'Stellar Address (starts with G)',
                    controller: _address,
                  ),
                  const SizedBox(height: 12),
                  SheetInput(
                    key: const ValueKey('stellar-cash-out-memo'),
                    icon: PhosphorIconsRegular.tag,
                    hint: 'Memo (needed for exchanges)',
                    controller: _memo,
                  ),
                  const SizedBox(height: 12),
                  SheetInput(
                    key: const ValueKey('stellar-cash-out-pin'),
                    icon: PhosphorIconsRegular.lock,
                    hint: 'Wallet PIN',
                    controller: _pin,
                    obscureText: true,
                    keyboardType: TextInputType.number,
                  ),
                  if (_notice != null) ...[
                    const SizedBox(height: 12),
                    InlineNotice(message: _notice!),
                  ],
                  const SizedBox(height: 16),
                  AppPrimaryButton(
                    label: 'Send USDC',
                    loading: _busy,
                    showArrow: false,
                    onPressed: _busy ? null : _submit,
                  ),
                ],
        ),
      ),
    );
  }
}

/// Links the app opens outside itself (audit F-52, 28 Nov 2026): web pages,
/// authenticator set-up and email only, never intent:, file:, tel: or other
/// schemes a server reply could slip in.
bool isOpenableExternalUrl(String url) {
  final uri = Uri.tryParse(url.trim());
  if (uri == null) return false;
  return const {'https', 'otpauth', 'mailto', 'web+stellar'}.contains(uri.scheme.toLowerCase());
}

Future<void> _openExternalUrl(String url) async {
  if (!isOpenableExternalUrl(url)) return;
  try {
    await const MethodChannel(
      'com.apkxchange.support/session_store',
    ).invokeMethod<void>('openUrl', {'url': url});
  } on MissingPluginException {
    await Clipboard.setData(ClipboardData(text: url));
  } on PlatformException {
    await Clipboard.setData(ClipboardData(text: url));
  }
}
