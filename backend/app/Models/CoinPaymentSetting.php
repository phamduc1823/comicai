<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CoinPaymentSetting extends Model
{
    use HasFactory;

    protected $table = 'coin_payment_settings';

    protected $fillable = [
        'bank_name',
        'bank_bin',
        'account_number',
        'account_name',
        'qr_image_path',
        'email_notification',
        'email_notification_enabled',
        'qr_expiration_minutes',
        'payment_notice',
        'policy_version',
        'policy_content',
    ];

    protected function casts(): array
    {
        return [
            'email_notification_enabled' => 'boolean',
            'qr_expiration_minutes' => 'integer',
        ];
    }

    /**
     * Retrieve the active payment configuration singleton.
     */
    public static function getActive(): self
    {
        try {
            return static::firstOrCreate(
                ['id' => 1],
                [
                    'bank_name' => 'MBBank (Ngân hàng Quân đội)',
                    'bank_bin' => '970422',
                    'account_number' => '0383389807',
                    'account_name' => 'PHAM VIET DUC',
                    'qr_image_path' => null,
                    'email_notification' => 'admin@bluetoon.com',
                    'email_notification_enabled' => true,
                    'qr_expiration_minutes' => 10,
                    'payment_notice' => 'Chuyển khoản chính xác số tiền và nội dung chuyển khoản hiển thị trên màn hình.',
                    'policy_version' => 'v1.0',
                    'policy_content' => "1. Người dùng bắt buộc chuyển khoản CHÍNH XÁC số tiền được hiển thị trên đơn hàng.\n2. Nội dung chuyển khoản phải chính xác tuyệt đối theo thông tin hệ thống cung cấp.\n3. Không tự ý thay đổi số tiền, nội dung chuyển khoản hoặc thông tin người nhận.\n4. Giao dịch chuyển sai số tiền hoặc sai nội dung có thể không được hệ thống ghi nhận tự động và phải được Admin kiểm tra thủ công.\n5. Theo chính sách của BlueToon, khoản tiền chuyển sai không được tự động quy đổi thành Coin hoặc tự động hoàn trả.\n6. Người dùng có trách nhiệm kiểm tra kỹ thông tin trước khi xác nhận chuyển khoản.\n7. Sau khi chuyển khoản thành công, Admin sẽ kiểm tra và xác nhận giao dịch. Coin được cộng vào tài khoản trong thời gian xử lý tối đa 24 giờ.",
                ]
            );
        } catch (\Throwable $e) {
            return new static([
                'id' => 1,
                'bank_name' => 'MBBank (Ngân hàng Quân đội)',
                'bank_bin' => '970422',
                'account_number' => '0383389807',
                'account_name' => 'PHAM VIET DUC',
                'qr_image_path' => null,
                'email_notification' => 'admin@bluetoon.com',
                'email_notification_enabled' => true,
                'qr_expiration_minutes' => 10,
                'payment_notice' => 'Chuyển khoản chính xác số tiền và nội dung chuyển khoản hiển thị trên màn hình.',
                'policy_version' => 'v1.0',
                'policy_content' => "1. Người dùng bắt buộc chuyển khoản CHÍNH XÁC số tiền được hiển thị trên đơn hàng.\n2. Nội dung chuyển khoản phải chính xác tuyệt đối theo thông tin hệ thống cung cấp.\n3. Không tự ý thay đổi số tiền, nội dung chuyển khoản hoặc thông tin người nhận.\n4. Giao dịch chuyển sai số tiền hoặc sai nội dung có thể không được hệ thống ghi nhận tự động và phải được Admin kiểm tra thủ công.\n5. Theo chính sách của BlueToon, khoản tiền chuyển sai không được tự động quy đổi thành Coin hoặc tự động hoàn trả.\n6. Người dùng có trách nhiệm kiểm tra kỹ thông tin trước khi xác nhận chuyển khoản.\n7. Sau khi chuyển khoản thành công, Admin sẽ kiểm tra và xác nhận giao dịch. Coin được cộng vào tài khoản trong thời gian xử lý tối đa 24 giờ.",
            ]);
        }
    }
}
