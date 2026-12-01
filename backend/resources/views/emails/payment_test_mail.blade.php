<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>Thử nghiệm cấu hình email thông báo nạp Coin</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f8fafc; margin: 0; padding: 24px; }
        .container { max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; border: 1px solid #e2e8f0; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05); }
        .header { background: #0f172a; padding: 24px; color: #ffffff; text-align: center; }
        .header h1 { margin: 0; font-size: 20px; color: #38bdf8; }
        .body { padding: 24px; }
        .success-box { background: #ecfdf5; border-left: 4px solid #10b981; padding: 12px 16px; margin: 16px 0; border-radius: 4px; color: #065f46; font-size: 14px; }
        .footer { background: #f8fafc; padding: 16px 24px; text-align: center; font-size: 12px; color: #94a3b8; border-top: 1px solid #e2e8f0; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>BlueToon – Kiểm Tra Cấu Hình Email</h1>
        </div>
        <div class="body">
            <div class="success-box">
                ✓ Email gửi thử nghiệm thành công! Cấu hình SMTP và địa chỉ nhận thông báo nạp Coin đang hoạt động chính xác.
            </div>
            <p><strong>Người gửi kiểm tra:</strong> {{ $admin?->name ?? 'Quản trị viên' }} ({{ $admin?->email }})</p>
            <p><strong>Thời gian thực hiện:</strong> {{ $timestamp }}</p>
        </div>
        <div class="footer">
            Hệ thống quản trị BlueToon.
        </div>
    </div>
</body>
</html>
