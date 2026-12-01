<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>Yêu cầu nạp Coin mới – #{{ $order->order_code }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f8fafc; margin: 0; padding: 24px; }
        .container { max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; border: 1px solid #e2e8f0; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05); }
        .header { background: #0f172a; padding: 24px; color: #ffffff; text-align: center; }
        .header h1 { margin: 0 0 8px; font-size: 20px; color: #38bdf8; }
        .badge { display: inline-block; background: #38bdf8; color: #0f172a; font-weight: bold; padding: 4px 10px; border-radius: 9999px; font-size: 13px; }
        .body { padding: 24px; }
        .info-table { width: 100%; border-collapse: collapse; margin: 16px 0; }
        .info-table td { padding: 10px 12px; border-bottom: 1px solid #f1f5f9; font-size: 14px; }
        .info-table td.label { font-weight: 600; color: #64748b; width: 40%; }
        .info-table td.value { font-weight: 600; color: #0f172a; }
        .highlight { color: #0284c7; font-weight: bold; }
        .alert-box { background: #eff6ff; border-left: 4px solid #3b82f6; padding: 12px 16px; margin: 20px 0; border-radius: 4px; font-size: 13px; color: #1e40af; }
        .footer { background: #f8fafc; padding: 16px 24px; text-align: center; font-size: 12px; color: #94a3b8; border-top: 1px solid #e2e8f0; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>BlueToon – Thông Báo Quản Trị</h1>
            <span class="badge">Đơn Nạp Coin Mới</span>
        </div>
        <div class="body">
            <p>Xin chào Ban Quản trị,</p>
            <p>Hệ thống vừa ghi nhận một yêu cầu nạp Coin mới qua chuyển khoản ngân hàng. Vui lòng đối chiếu số dư thực tế trong tài khoản trước khi duyệt giao dịch.</p>

            <table class="info-table">
                <tr>
                    <td class="label">Mã giao dịch:</td>
                    <td class="value highlight">#{{ $order->order_code }}</td>
                </tr>
                <tr>
                    <td class="label">Người dùng:</td>
                    <td class="value">{{ $order->user?->name ?? 'Người dùng' }} ({{ $order->user?->email }})</td>
                </tr>
                <tr>
                    <td class="label">ID tài khoản:</td>
                    <td class="value">#{{ $order->user_id }}</td>
                </tr>
                <tr>
                    <td class="label">Gói nạp:</td>
                    <td class="value">{{ $order->coin_amount }} Coin</td>
                </tr>
                <tr>
                    <td class="label">Số tiền cần nhận:</td>
                    <td class="value highlight">{{ number_format($order->payment_amount, 0, ',', '.') }} VNĐ</td>
                </tr>
                <tr>
                    <td class="label">Nội dung chuyển khoản:</td>
                    <td class="value" style="font-family: monospace; font-size: 15px; color: #dc2626;">{{ $order->transfer_content }}</td>
                </tr>
                <tr>
                    <td class="label">Tài khoản nhận:</td>
                    <td class="value">{{ $order->bank_account_name }} – {{ $order->bank_account_number }} ({{ $order->bank_code }})</td>
                </tr>
                <tr>
                    <td class="label">Thời gian gửi yêu cầu:</td>
                    <td class="value">{{ now()->format('d/m/Y H:i:s') }} (Tạo đơn: {{ $order->created_at?->format('d/m/Y H:i:s') }})</td>
                </tr>
                <tr>
                    <td class="label">Hạn thanh toán QR:</td>
                    <td class="value">{{ $order->expires_at?->format('d/m/Y H:i:s') }}</td>
                </tr>
            </table>

            <div style="text-align: center; margin: 24px 0;">
                <a href="{{ url('/admin/coin-orders') }}" style="display: inline-block; background: #0284c7; color: #ffffff; text-decoration: none; padding: 12px 24px; border-radius: 8px; font-weight: 600; font-size: 14px;">
                    Đi đến Quản lý Đơn nạp Coin →
                </a>
            </div>

            <div class="alert-box">
                <strong>Lưu ý đối chiếu:</strong> Chỉ bấm <em>"XÁC NHẬN ĐÃ NHẬN TIỀN"</em> trong trang quản trị khi tiền thực nhận đã được ghi có vào tài khoản ngân hàng và khớp đúng mã giao dịch <strong>{{ $order->order_code }}</strong>.
            </div>
        </div>
        <div class="footer">
            Email tự động từ hệ thống thanh toán BlueToon. Vui lòng không trả lời thư này.
        </div>
    </div>
</body>
</html>
