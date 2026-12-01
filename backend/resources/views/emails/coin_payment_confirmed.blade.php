<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>Xác nhận nạp Coin thành công – #{{ $order->order_code }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f8fafc; margin: 0; padding: 24px; }
        .container { max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; border: 1px solid #e2e8f0; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05); }
        .header { background: #0f172a; padding: 24px; color: #ffffff; text-align: center; }
        .header h1 { margin: 0 0 8px; font-size: 20px; color: #10b981; }
        .badge { display: inline-block; background: #10b981; color: #ffffff; font-weight: bold; padding: 4px 10px; border-radius: 9999px; font-size: 13px; }
        .body { padding: 24px; }
        .info-table { width: 100%; border-collapse: collapse; margin: 16px 0; }
        .info-table td { padding: 10px 12px; border-bottom: 1px solid #f1f5f9; font-size: 14px; }
        .info-table td.label { font-weight: 600; color: #64748b; width: 40%; }
        .info-table td.value { font-weight: 600; color: #0f172a; }
        .highlight { color: #059669; font-weight: bold; }
        .footer { background: #f8fafc; padding: 16px 24px; text-align: center; font-size: 12px; color: #94a3b8; border-top: 1px solid #e2e8f0; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>BlueToon – Nạp Coin Thành Công</h1>
            <span class="badge">Đã Xác Nhận</span>
        </div>
        <div class="body">
            <p>Xin chào <strong>{{ $order->user?->name ?? 'Độc giả' }}</strong>,</p>
            <p>Giao dịch nạp Coin của bạn đã được Quản trị viên đối chiếu và xác nhận thành công. Số Coin tương ứng đã được cộng vào Ví Coin của bạn.</p>

            <table class="info-table">
                <tr>
                    <td class="label">Mã giao dịch:</td>
                    <td class="value">#{{ $order->order_code }}</td>
                </tr>
                <tr>
                    <td class="label">Số Coin được cộng:</td>
                    <td class="value highlight">+{{ $order->coin_amount }} Coin</td>
                </tr>
                <tr>
                    <td class="label">Số tiền thanh toán:</td>
                    <td class="value">{{ number_format($order->payment_amount, 0, ',', '.') }} VNĐ</td>
                </tr>
                <tr>
                    <td class="label">Thời gian xác nhận:</td>
                    <td class="value">{{ $order->paid_at?->format('d/m/Y H:i:s') ?? now()->format('d/m/Y H:i:s') }}</td>
                </tr>
                @if($order->bank_reference)
                <tr>
                    <td class="label">Mã tham chiếu ngân hàng:</td>
                    <td class="value" style="font-family: monospace;">{{ $order->bank_reference }}</td>
                </tr>
                @endif
            </table>

            <p>Bạn có thể sử dụng Coin ngay bây giờ để mở khóa bản quyền các bộ truyện VIP yêu thích trên BlueToon.</p>
        </div>
        <div class="footer">
            Cảm ơn bạn đã đồng hành và ủng hộ các tác giả truyện tranh trên BlueToon!
        </div>
    </div>
</body>
</html>
