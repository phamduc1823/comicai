<script setup lang="ts">
import PolicyDocument from '@/components/legal/PolicyDocument.vue'
import type { PolicySection } from '@/types/policy'

// Phải khớp với backend/config/legal.php.
const POLICY_VERSION = '2026-12-18'

const sections: PolicySection[] = [
  {
    id: 'pham-vi',
    title: 'Phạm vi áp dụng',
    paragraphs: [
      'Điều khoản này áp dụng cho mọi người truy cập, đăng ký tài khoản, đọc truyện, mua truyện VIP hoặc đăng tải nội dung trên BlueToon. Khi tiếp tục sử dụng website, bạn đồng ý với các điều khoản dưới đây.',
      'BlueToon là sản phẩm của đồ án tốt nghiệp, được xây dựng cho mục đích học tập và nghiên cứu. Mục đích học tập không miễn trừ nghĩa vụ tôn trọng quyền tác giả của bất kỳ ai sử dụng website.',
    ],
  },
  {
    id: 'giai-thich',
    title: 'Giải thích từ ngữ',
    items: [
      'Người đăng: tài khoản tác giả (Creator) tạo bộ truyện, đăng chương hoặc tải hình ảnh lên BlueToon.',
      'Chủ thể quyền: tác giả, chủ sở hữu quyền tác giả, quyền liên quan hoặc người được họ ủy quyền hợp pháp.',
      'Nội dung: tên truyện, ảnh bìa, trang truyện, lời thoại, bản dịch, mô tả và mọi dữ liệu do người đăng cung cấp.',
      'Coin: đơn vị dùng trong BlueToon để mua truyện VIP.',
    ],
  },
  {
    id: 'nguoi-dang',
    title: 'Cam kết và trách nhiệm của người đăng',
    paragraphs: ['Khi đăng truyện, người đăng cam kết ít nhất một trong các điều sau là đúng đối với toàn bộ nội dung:'],
    items: [
      'Người đăng là tác giả hoặc chủ sở hữu quyền tác giả.',
      'Người đăng được chủ thể quyền ủy quyền hoặc cho phép đăng tải, kể cả cho phép dịch và thu phí nếu có.',
      'Nội dung thuộc về công chúng hoặc được phát hành theo giấy phép mở, và người đăng tuân thủ đầy đủ điều kiện của giấy phép, gồm cả việc ghi nguồn.',
    ],
    note: 'Người đăng tự chịu trách nhiệm trước pháp luật về nội dung mình đăng và về tính trung thực của cam kết này. Việc quản trị viên duyệt truyện không phải là xác nhận nội dung đó hợp pháp về bản quyền.',
  },
  {
    id: 'bi-cam',
    title: 'Nội dung không được đăng',
    items: [
      'Truyện sao chép, quét, chụp lại hoặc tải từ nguồn khác khi chưa được chủ thể quyền cho phép.',
      'Bản dịch, bản chuyển thể hoặc bản chỉnh sửa khi chưa được phép của chủ sở hữu tác phẩm gốc.',
      'Nội dung xóa, che hoặc sửa tên tác giả, dấu bản quyền hay thông tin quản lý quyền.',
      'Nội dung mạo danh tác giả, nhóm dịch hoặc nhà xuất bản.',
      'Nội dung khác bị pháp luật Việt Nam cấm.',
    ],
  },
  {
    id: 'quyen-noi-dung',
    title: 'Quyền đối với nội dung',
    paragraphs: [
      'Người đăng hoặc chủ thể quyền vẫn giữ nguyên quyền của mình đối với tác phẩm. Người đăng chỉ cho phép BlueToon lưu trữ, hiển thị, tạo bản thu nhỏ và cung cấp nội dung tới người đọc trong phạm vi vận hành website.',
      'Người đọc chỉ được đọc cho mục đích cá nhân. Mua truyện VIP là mua quyền đọc trên BlueToon, không phải mua quyền tác giả; người đọc không được sao chép, phát tán hoặc kinh doanh lại nội dung.',
    ],
  },
  {
    id: 'doanh-thu',
    title: 'Doanh thu truyện VIP và rút tiền',
    items: [
      'Khi độc giả mua một truyện VIP, người đăng nhận 70% giá bán và BlueToon giữ 30% để vận hành hệ thống.',
      'Người đăng rút được phần doanh thu từ 50.000 đồng mỗi lần, không mất phí. Quy đổi khi rút: 1 Coin = 1.000 đồng.',
      'Coin tự nạp và Coin được tặng không rút được thành tiền.',
    ],
    note: 'Điều kiện đầy đủ nằm trong trang “Quy định người đăng truyện”. Người đăng phải đồng ý với các điều kiện này khi đăng ký.',
  },
  {
    id: 'khieu-nai',
    title: 'Gửi khiếu nại bản quyền',
    paragraphs: ['Chủ thể quyền gửi khiếu nại tới bluetoon@gmail.com. Hồ sơ được xem là đầy đủ khi có:'],
    items: [
      'Họ tên hoặc tên tổ chức, thông tin liên hệ; giấy ủy quyền nếu khiếu nại thay người khác.',
      'Tên tác phẩm và tài liệu chứng minh quyền, ví dụ giấy chứng nhận đăng ký, hợp đồng, bản gốc hoặc bằng chứng công bố lần đầu.',
      'Đường dẫn cụ thể tới truyện hoặc chương bị cho là vi phạm trên BlueToon.',
      'Mô tả phần nội dung bị vi phạm và yêu cầu xử lý.',
      'Cam kết thông tin cung cấp là trung thực và chịu trách nhiệm về khiếu nại của mình.',
    ],
    note: 'Người đọc phát hiện dấu hiệu vi phạm có thể dùng nút “Báo cáo” và chọn lý do “Vi phạm bản quyền”. Báo cáo này giúp quản trị viên kiểm tra, nhưng không thay thế hồ sơ của chủ thể quyền.',
  },
  {
    id: 'go-bo',
    title: 'Quy trình xử lý và gỡ bỏ',
    paragraphs: ['Các thời hạn dưới đây là cam kết vận hành của BlueToon. Nếu pháp luật hoặc cơ quan có thẩm quyền yêu cầu thời hạn ngắn hơn, BlueToon thực hiện theo yêu cầu đó.'],
    items: [
      'Tiếp nhận: phản hồi người khiếu nại trong 3 ngày làm việc và yêu cầu bổ sung nếu hồ sơ còn thiếu.',
      'Gỡ bỏ: khi hồ sơ đầy đủ và có căn cứ, truyện bị gỡ hoàn toàn khỏi trang công khai, gồm tất cả chương liên quan.',
      'Thông báo: người đăng được thông báo việc gỡ truyện và lý do.',
      'Phản hồi: người đăng có 7 ngày kể từ khi nhận thông báo để gửi tài liệu chứng minh quyền sử dụng hợp pháp.',
      'Kết luận: truyện chỉ được khôi phục khi người đăng chứng minh được quyền, hai bên thỏa thuận, hoặc có quyết định của cơ quan có thẩm quyền.',
    ],
  },
  {
    id: 'hoan-tien',
    title: 'Hoàn tiền khi truyện VIP bị gỡ vì bản quyền',
    items: [
      'Người đã mua truyện được hoàn toàn bộ số Coin đã trả cho truyện đó vào ví BlueToon; quyền đọc truyện đồng thời chấm dứt.',
      'Toàn bộ phần doanh thu người đăng đã nhận từ các giao dịch được hoàn sẽ bị thu hồi.',
      'Nếu số dư ví của người đăng không đủ, phần còn thiếu được ghi thành khoản nợ và trừ vào doanh thu phát sinh sau đó.',
      'BlueToon không giữ lại phần phí nền tảng của các giao dịch đã hoàn.',
      'Yêu cầu bồi thường thiệt hại của chủ thể quyền, nếu có, do người đăng và chủ thể quyền giải quyết theo thỏa thuận hoặc theo pháp luật.',
    ],
    note: 'Quản trị viên thực hiện hoàn Coin cho từng giao dịch sau khi có kết luận xử lý. Người mua có thể xem khoản hoàn trong lịch sử ví.',
  },
  {
    id: 'che-tai',
    title: 'Biện pháp đối với tài khoản vi phạm',
    items: [
      'Từ chối duyệt hoặc gỡ bộ truyện, chương vi phạm.',
      'Thu hồi quyền tác giả (Creator) khi vi phạm nghiêm trọng hoặc tái phạm.',
      'Khóa tài khoản khi cố ý gian lận, mạo danh hoặc khiếu nại sai sự thật nhiều lần.',
      'Cung cấp thông tin cho cơ quan có thẩm quyền khi có yêu cầu hợp pháp.',
    ],
  },
  {
    id: 'trach-nhiem-bluetoon',
    title: 'Trách nhiệm của BlueToon',
    paragraphs: [
      'BlueToon cung cấp nền tảng để người đăng chia sẻ nội dung, duy trì kênh báo cáo, kiểm duyệt và xử lý khiếu nại có căn cứ. Trong phạm vi pháp luật cho phép, BlueToon không chịu trách nhiệm thay cho người đăng đối với hành vi xâm phạm quyền của người đăng.',
      'Quy định này không loại trừ những nghĩa vụ mà pháp luật bắt buộc chủ quản nền tảng phải thực hiện.',
    ],
  },
  {
    id: 'phap-luat',
    title: 'Căn cứ pháp luật và giải quyết tranh chấp',
    items: [
      'Luật Sở hữu trí tuệ số 50/2005/QH11 và các luật sửa đổi, bổ sung, gồm Luật số 131/2025/QH15 có hiệu lực từ ngày 01/04/2026.',
      'Các nghị định, văn bản hướng dẫn về quyền tác giả, quyền liên quan đang có hiệu lực tại thời điểm xử lý.',
    ],
    paragraphs: ['Các bên ưu tiên thương lượng. Nếu không đạt thỏa thuận, tranh chấp được giải quyết tại cơ quan có thẩm quyền theo pháp luật Việt Nam. Khi điều khoản này khác với quy định pháp luật, quy định pháp luật được áp dụng.'],
  },
  {
    id: 'thay-doi',
    title: 'Thay đổi điều khoản và liên hệ',
    paragraphs: [
      'BlueToon có thể cập nhật điều khoản và sẽ ghi ngày phiên bản ở đầu trang. Hệ thống lưu thời điểm và phiên bản mà người đăng đã xác nhận khi tạo truyện.',
      'Mọi câu hỏi xin gửi về bluetoon@gmail.com.',
    ],
  },
]
</script>

<template>
  <PolicyDocument
    title="Điều khoản dịch vụ và chính sách bản quyền"
    :version="POLICY_VERSION"
    :sections="sections"
  />
</template>
