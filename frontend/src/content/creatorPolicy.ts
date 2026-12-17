import type { PolicySection } from '@/types/policy'

// Phải khớp với creator_policy_version trong backend/config/legal.php.
export const CREATOR_POLICY_VERSION = '2026-12-17'

export const CREATOR_POLICY_TITLE = 'Quy định và cam kết của người đăng truyện'

export const CREATOR_POLICY_SECTIONS: PolicySection[] = [
  {
    id: 'doi-tuong',
    title: 'Đối tượng và điều kiện đăng ký',
    paragraphs: [
      'Quy định này áp dụng cho người muốn trở thành người đăng truyện (tác giả) trên BlueToon. Người chỉ đọc truyện không thuộc diện này.',
    ],
    items: [
      'Đủ 18 tuổi, hoặc có sự đồng ý của người đại diện theo pháp luật.',
      'Có tài khoản BlueToon đang hoạt động và đã xác minh email.',
      'Có số điện thoại di động của chính mình và đã nhập đúng mã xác minh.',
      'Đã đọc hết quy định này và đồng ý cam kết trách nhiệm bản quyền.',
    ],
    note: 'BlueToon không yêu cầu ảnh căn cước, giấy tờ tùy thân hay ảnh chân dung. Không gửi các giấy tờ này qua biểu mẫu, tin nhắn hoặc email.',
  },
  {
    id: 'xet-duyet',
    title: 'Xét duyệt hồ sơ',
    items: [
      'Quản trị viên xem bút danh, phần giới thiệu, lý do đăng ký và tác phẩm mẫu rồi quyết định duyệt hoặc từ chối kèm lý do.',
      'Người đăng ký chỉ đăng được truyện sau khi hồ sơ được duyệt. Hồ sơ bị từ chối được sửa và gửi lại.',
      'Mỗi truyện vẫn phải qua kiểm duyệt riêng trước khi hiển thị công khai.',
    ],
    note: 'Việc duyệt hồ sơ hoặc duyệt truyện không phải là xác nhận nội dung hợp pháp về bản quyền.',
  },
  {
    id: 'cam-ket-ban-quyen',
    title: 'Cam kết bản quyền',
    paragraphs: ['Người đăng cam kết:'],
    items: [
      'Chỉ đăng truyện do mình sáng tác, hoặc truyện mình có quyền đăng hợp pháp.',
      'Không đăng truyện sao chép, quét, dịch, chuyển thể hoặc đăng lại từ nơi khác khi chưa được chủ sở hữu quyền tác giả cho phép.',
      'Không xóa, che hoặc sửa tên tác giả, dấu bản quyền và thông tin nguồn.',
      'Không nhận tác phẩm của người khác là của mình; ghi đúng tên tác giả khi được phép đăng lại.',
      'Nếu tác phẩm có nhiều tác giả, đã được tất cả những người có quyền đồng ý.',
    ],
  },
  {
    id: 'dang-lai',
    title: 'Điều kiện khi đăng lại tác phẩm của người khác',
    paragraphs: [
      'Người đăng lại phải có ít nhất một trong các căn cứ sau trước khi đăng, và cung cấp cho BlueToon khi được yêu cầu:',
    ],
    items: [
      'Hợp đồng chuyển nhượng hoặc chuyển quyền sử dụng quyền tác giả.',
      'Giấy ủy quyền hoặc văn bản đồng ý của chủ sở hữu quyền tác giả, gồm cả trao đổi bằng email xác định được người gửi.',
      'Giấy phép mở của tác phẩm, ví dụ Creative Commons, kèm đường dẫn nguồn. Giấy phép cấm mục đích thương mại thì không được đăng thành truyện VIP.',
      'Căn cứ cho thấy tác phẩm đã thuộc về công chúng.',
    ],
    note: 'Văn bản cho phép cần nêu rõ: tên tác phẩm, bên cho phép, bên được phép, phạm vi sử dụng (đăng trực tuyến, dịch, thu phí), thời hạn và thông tin liên hệ. Ghi “nguồn sưu tầm” không thay thế cho sự cho phép.',
  },
  {
    id: 'trach-nhiem',
    title: 'Trách nhiệm khi có khiếu nại hoặc vi phạm',
    items: [
      'Người đăng tự chịu trách nhiệm trước pháp luật về nội dung mình đăng.',
      'Khi có khiếu nại, người đăng phải giải trình và cung cấp giấy tờ trong 7 ngày kể từ khi nhận thông báo.',
      'Khiếu nại đầy đủ và có căn cứ thì truyện bị gỡ hoàn toàn.',
      'Với truyện VIP, người mua được hoàn toàn bộ Coin; doanh thu của người đăng từ truyện đó bị thu hồi, phần thiếu được ghi nợ.',
      'Người đăng tự giải quyết yêu cầu bồi thường thiệt hại của chủ thể quyền theo thỏa thuận hoặc quyết định của cơ quan có thẩm quyền.',
      'Vi phạm nghiêm trọng hoặc tái phạm dẫn tới thu hồi quyền đăng truyện. Tùy mức độ, người vi phạm có thể chịu trách nhiệm dân sự, hành chính hoặc hình sự theo pháp luật.',
    ],
  },
  {
    id: 'du-lieu',
    title: 'Số điện thoại và dữ liệu cam kết',
    items: [
      'BlueToon lưu số điện thoại, thời điểm xác minh, thời điểm và phiên bản cam kết bạn đã đồng ý.',
      'Mục đích: liên hệ khi có khiếu nại và làm căn cứ xác định người đăng đã cam kết. Không dùng cho quảng cáo, không bán cho bên thứ ba.',
      'Số điện thoại được mã hóa khi lưu, chỉ quản trị viên xem được và không hiển thị công khai.',
      'Bạn có quyền yêu cầu xem, sửa, xóa hoặc rút lại sự đồng ý bằng email từ địa chỉ đã đăng ký tới bluetoon@gmail.com. Khi rút lại, quyền đăng truyện có thể bị dừng; dữ liệu cần cho khiếu nại đang giải quyết được xóa sau khi khiếu nại kết thúc.',
    ],
  },
  {
    id: 'can-cu',
    title: 'Căn cứ pháp luật',
    items: [
      'Luật Sở hữu trí tuệ số 50/2005/QH11 và các luật sửa đổi, bổ sung, gồm Luật số 131/2025/QH15 có hiệu lực từ ngày 01/04/2026: quyền tác giả, việc cho phép sử dụng tác phẩm và xử lý xâm phạm quyền.',
      'Luật Bảo vệ dữ liệu cá nhân số 91/2025/QH15 và Nghị định số 356/2025/NĐ-CP, có hiệu lực từ ngày 01/01/2026: sự đồng ý và quyền của chủ thể dữ liệu.',
      'Bộ luật Dân sự: giao dịch dân sự, ủy quyền và bồi thường thiệt hại.',
      'Quy định của pháp luật hình sự về tội xâm phạm quyền tác giả, quyền liên quan.',
    ],
    note: 'Các văn bản được áp dụng theo nội dung đang có hiệu lực tại thời điểm xử lý. Khi quy định này khác với pháp luật, pháp luật được áp dụng.',
  },
  {
    id: 'hieu-luc',
    title: 'Giá trị của cam kết',
    paragraphs: [
      'Khi tích chọn cam kết và gửi hồ sơ, bạn xác nhận đã đọc, hiểu và đồng ý với quy định này, cùng với Điều khoản dịch vụ và chính sách bản quyền của BlueToon. Hệ thống lưu thời điểm và phiên bản đã đồng ý để làm căn cứ về sau.',
    ],
  },
]
