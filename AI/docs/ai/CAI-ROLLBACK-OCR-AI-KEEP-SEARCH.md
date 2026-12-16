# CAI — Rollback OCR và AI (giữ Search) — 16/12/2026

Branch `main`, HEAD `b6bc2b8` (không đổi). Không git add/commit/push/reset/checkout/clean/stash. Trạng thái: chờ chủ dự án nghiệm thu.

## A. Tổng quan
- Trước: OCR (sidecar, job, 8 bảng theo migration), AI Chapter Summary, quyền/yêu cầu bật tóm tắt theo truyện, bố cục đọc `reading_layout`, knowledge retriever và media processor, cùng AI Search.
- Sau: chỉ còn AI Search và phần nền Search dùng.

## B. Backend
- Đã xoá: `Services/AI/OCR`, `Services/AI/Summary`, `AiSummaryAccessService`, `AiKnowledgeRetriever`, `AiMediaProcessor`, 3 controller (OCR trigger, Admin/Creator summary request), 2 job, command recover OCR, 9 model, 2 notification, 3 exception, `config/ocr.php`, 13 migration, các test OCR/Summary/layout.
- Đã sửa: 5 controller chương/truyện (bỏ lời gọi OCR, giữ khoá chương), Comic/Chapter/User, ChapterPolicy, request/resource, NotificationService, AppServiceProvider, `routes/api.php`, `config/{ai,queue,filesystems}.php`, GeminiClient (bỏ upload file media), AiProviderManager (chỉ còn feature `search`).
- `ChapterLockService` chuyển sang `app/Services` (khoá chống ghi đè khi duyệt/sửa ảnh, không phải OCR). Việc dọn file ảnh khi xoá truyện được chuyển vào `CreatorComicController`.
- Route đã gỡ: `creator|admin .../chapters/{chapter}/ocr[/status]`, `creator/comics/{id}/ai-summary[-requests]`, `admin/comics/{id}/ai-summary`, `admin/ai-summary-requests/*`.
- composer/npm: không gỡ gói nào (không có gói chỉ dành cho OCR/AI). Gói Python và venv nằm trong `tools/ocr` đã xoá.

## C. Frontend
- Xoá `AdminAiSummaryPanel`, `CreatorAiSummaryPanel`, `utils/readingLayout.ts`, 2 test.
- Sửa `AdminComicDetailPage` (badge bố cục, nút, panel, modal), `CreatorComicFormPage` (chọn bố cục), service/type/store/composable, `NotificationBell`, `package.json`.
- Search: không sửa file nào của frontend Search.

## D. Database `comicai`
- Sao lưu: `D:\Study\UTC\ky4\doan\comicai-rollback-backup-20261216\` (`comicai-full-before-rollback.sql` đã khôi phục thử, 57 bảng khớp số dòng; `comicai-immediately-before-rollback.sql`; `comicai-after-rollback.sql`).
- Rollback: `2026_12_18_000001`, `2026_12_17_000002`, `2026_12_17_000001`, `2026_12_16_000001`.
- Bỏ bảng `comic_ai_summary_audits` (5 dòng), `comic_ai_summary_requests` (1 dòng); bỏ cột `comics.ai_summary_enabled`, `comics.reading_layout`; xoá 4 notification AI Summary.
- Giữ: mọi bảng khác (số dòng không đổi), `comics.ai_summary`, `embedding`, `embedding_hash`; dữ liệu truyện không đổi (so hash). 49 migration đã chạy; 2 migration `ai_usage_logs` vẫn pending như trước.
- Các bảng OCR/Summary chương chưa từng được tạo trên `comicai`.

## E. Kiểm thử
| Nghiệp vụ | Kết quả | Bằng chứng |
|---|---|---|
| Authentication, phân quyền | PASS | 17/17 (HTTP trên bản sao MySQL) |
| Creator | PASS | 15/15 |
| Chapter Management | PASS | 14/14 |
| Admin | PASS | 17/17 |
| Reader | PASS | 8/8 |
| Free/VIP | PASS | 3/3 |
| Coin/Wallet | PASS | 7/7 |
| Payment (đơn nạp, admin xác nhận) | PASS | 4/4; chuyển khoản ngân hàng thật NOT VERIFIED |
| Withdrawal | PASS một phần | 7/7 xem doanh thu/số dư/danh sách; tạo và xử lý lệnh rút thật NOT VERIFIED trên MySQL (chỉ có PHPUnit SQLite) |
| Search | PASS | 16 request API trước/sau chỉ lệch `updated_at` một bản ghi (đã đổi trước rollback); 109 test; tìm trên giao diện |
| Gemini thật, semantic search | NOT VERIFIED | AI đang tắt, không gọi dịch vụ ngoài |
| Backend test | PASS so với mốc | 1122 test, 29 lỗi có từ trước (cùng tên), 5 skipped. Trước: 1385 test, 29 lỗi |
| Frontend build | PASS | `npm run build` |
| Frontend test | 30 đạt, 18 lỗi | cùng danh sách lỗi như trước khi gỡ |
| Redis queue, docker compose chạy thật | NOT RUN | |

Kịch bản và kết quả luồng nghiệp vụ: `flows.py`, `flow-results.json` trong thư mục sao lưu.

## F. Còn lại có chủ đích
- Nền AI dùng chung với Search: provider manager, Gemini client, quota, coordinator, usage tracker, orchestrator, prompt manager, `RequestIdMiddleware`, `AiCoinBillingService` (dependency của quota; chỉ đọc số dư), `ai_usage_logs`.
- `comics.ai_summary` và khối hiển thị trên trang chi tiết truyện: có từ trước, Search đọc.
- `redis_ai` và `ai-queue-worker`: chạy job embedding.
- Tài liệu triển khai OCR/Summary/gợi ý/điều chỉnh phạm vi AI đã được dọn (250 file, gồm `.pytest_cache`); bản sao và danh sách nằm trong thư mục sao lưu (`docs-before-cleanup.tar.gz`, `cleanup-delete-list.txt`). Giữ lại: báo cáo nền Gemini và AI Search trong `AI/reports/`, `ADR-002`, nhật ký dự án.
- `.env`, `.env.ocr-test.local`, `.env.staging.local`: không đụng. Biến AI/OCR cũ trong đó (nếu có) không còn được đọc.
- Container `comicai-ai-phase052-mysql` và toàn bộ `comicai-staging-*`: không đụng. Staging vẫn chạy image cũ.

## Việc cần lưu ý
- Khởi động lại `php artisan queue:work` đang chạy từ trước để nó nạp mã mới.
- Job embedding nằm ở queue `ai-low`; `queue:work` mặc định không xử lý (có từ trước).
- Venv, model, tesseract trong `tools/ocr` đã xoá và không nằm trong bản sao lưu (tải lại được). Dataset ảnh benchmark có trong bản sao lưu.

## Tổ chức lại thư mục gốc (16/12/2026)
- `docs/` → `AI/docs/`; `reports/` → `AI/docs/reports/`; `sessions/` → `AI/docs/sessions/`; `BLUETOON_SYSTEM_CONTEXT.md` → `AI/`. Đường dẫn cũ trong phụ lục H là vị trí trước khi chuyển.
- `.gitignore`: vẫn bỏ qua `AI/`, trừ `AI/docs/`.
- Đã xoá `.env.ocr-test.local`. Bản sao: `before-restructure.tar.gz` trong thư mục sao lưu.

## H. Phụ lục — file đã xoá khi dọn tài liệu (250 file)

```
.pytest_cache/.gitignore
.pytest_cache/CACHEDIR.TAG
.pytest_cache/README.md
.pytest_cache/v/cache/lastfailed
.pytest_cache/v/cache/nodeids
AI/reports/CAI-AI-OCR-1-BENCHMARK-REPORT.md
AI/reports/CAI-AI-OCR-1-DATASET-PREPARATION-REPORT.md
AI/reports/CAI-AI-OCR-1-EVIDENCE-LOG.md
AI/reports/CAI-AI-OCR-1.1-ENVIRONMENT-SETUP-REPORT.md
AI/reports/CAI-AI-OCR-1.2-FULL-BENCHMARK-REPORT.md
AI/reports/CAI-AI-OCR-1.2-REVIEW-REPORT.md
AI/reports/CAI-AI-OCR-1.3-HYBRID-BENCHMARK-REPORT.md
AI/reports/CAI-AI-OCR-ACCEPTANCE-CRITERIA.md
AI/reports/CAI-AI-OCR-DATA-ARCHITECTURE.md
AI/reports/CAI-AI-OCR-DESIGN-REVIEW.md
AI/reports/CAI-AI-OCR-ENGINE-EVALUATION.md
AI/reports/CAI-AI-OCR-IMPLEMENTATION-PLAN.md
AI/reports/CAI-AI-OCR-PHASE1B-API-CONTRACT.md
AI/reports/CAI-AI-OCR-PHASE1B-ARCHITECTURE.md
AI/reports/CAI-AI-OCR-PHASE1B-DATA-ARCHITECTURE.md
AI/reports/CAI-AI-OCR-PHASE1B-IMPLEMENTATION-REPORT.md
AI/reports/CAI-AI-OCR-PHASE1B-SECURITY-REVIEW.md
AI/reports/CAI-AI-OCR-PIPELINE-DESIGN.md
AI/reports/CAI-AI-OCR-SEARCH-SUMMARY-INTEGRATION.md
AI/reports/CAI-AI-OCR-SECURITY-REVIEW.md
AI/reports/CAI-AI-PHASE1A.3-RECOMMENDATIONS-MOCK-VALIDATION.md
AI/reports/CAI-AI-PHASE1A.4-API-CONTRACT.md
AI/reports/CAI-AI-PHASE1A.4-DATA-ARCHITECTURE.md
AI/reports/CAI-AI-PHASE1A.4-RECOMMENDATION-ARCHITECTURE.md
AI/reports/CAI-AI-PHASE1A.4-RECOMMENDATION-IMPLEMENTATION-PLAN.md
AI/reports/CAI-AI-PHASE1A.4-SECURITY-REVIEW.md
AI/reports/CAI-AI-SCOPE-REALIGNMENT-AUDIT.md
AI/reports/CAI-AI-SCOPE-REALIGNMENT-CHANGELOG.md
AI/reports/CAI-AI-SCOPE-REALIGNMENT-PLAN.md
AI/reports/CAI-AI-SCOPE-REALIGNMENT-REGRESSION.md
AI/reports/CAI-CHAPTER-SUMMARY-EXISTING-IMPLEMENTATION-AUDIT.md
AI/reports/evidence/2026-12-15_CAI-AI-OCR-1.2_benchmark.log
AI/reports/evidence/2026-12-15_CAI-AI-OCR-1.2_review_rerun.log
AI/reports/evidence/2026-12-15_CAI-AI-OCR-1.3_option_a.log
AI/reports/evidence/2026-12-15_CAI-AI-OCR-1.3_option_b.log
AI/reports/evidence/2026-12-15_CAI-AI-OCR-1.3_option_c.log
AI/reports/evidence/2026-12-15_CAI-AI-PHASE1A.3_recommendations_mock_validation.log
AI/reports/evidence/2026-12-15_CAI-AI-PHASE1A.4_finding_remediation_regression.log
AI/reports/evidence/2026-12-15_CAI-AI-SCOPE-REALIGNMENT_regression.log
AI/reports/evidence/ocr13_option_a_results.json
AI/reports/evidence/ocr13_option_b_results.json
AI/reports/evidence/ocr13_option_c_results.json
AI/reports/evidence/ocr1_benchmark_results.json
AI/testing/ocr-benchmark/README.md
docs/ai/CAI-OCR-SUMMARY-HANDOFF.md
docs/ai/CAI-OCR-SUMMARY-TIMELINE.md
docs/ai/CAI-QUEUE-INTEGRATION-FIX.md
docs/ai/chapter-summary/CAI-AI-CHAPTER-SUMMARY-P1.7.0-ARCHITECTURE-AUDIT.md
docs/ai/chapter-summary/CAI-AI-CHAPTER-SUMMARY-P1.7.1-FIX-STALE-ON-PUBLISH.md
docs/ai/chapter-summary/CAI-AI-CHAPTER-SUMMARY-P1.7.2-DECISIONS.md
docs/ai/chapter-summary/CAI-AI-CHAPTER-SUMMARY-P1.7.3-SCHEMA-MODELS.md
docs/ai/chapter-summary/CAI-AI-CHAPTER-SUMMARY-P1.7.4-ELIGIBILITY-STALE.md
docs/ai/chapter-summary/CAI-AI-CHAPTER-SUMMARY-P1.7.5-GENERATION-MOCK.md
docs/ai/chapter-summary/CAI-AI-CHAPTER-SUMMARY-P1.7.6a-ACCESS-GATES.md
docs/ai/chapter-summary/evidence/ProbePublishTest.php
docs/ai/ocr/CAI-OCR-P1.6.4.1-OVERLAP-HARDENING-REPORT.md
docs/ai/ocr/CAI-OCR-P1.6.5.0-VIETNAMESE-ONLY-ARCHITECTURE-REVIEW.md
docs/ai/ocr/CAI-OCR-P1.6.5.1-S0-S1-REPORT.md
docs/ai/ocr/CAI-OCR-P1.6.5.2-S2-REPORT.md
docs/ai/ocr/CAI-OCR-POST-CLEANUP-E2E-VERIFICATION-REPORT.md
docs/ai/ocr/CAI-PROJECT-OCR-DIRECTORY-MAPPING.md
docs/ai/ocr/CAI-PROJECT-OCR-FULL-MIGRATION-CLEANUP-REPORT.md
docs/ai/ocr/evidence/2026-12-15_stage_b_pytest.log
docs/ai/ocr/evidence/2026-12-15_stage_c_d_laravel_e2e.json
docs/ai/ocr/evidence/2026-12-15_stage_c_d_uvicorn_stderr.log
docs/ai/ocr/evidence/2026-12-15_stage_c_d_uvicorn_stdout.log
docs/ai/ocr/evidence/2026-12-15_stage_e_laravel_regression.log
docs/ai/ocr/evidence/2026-12-15_stage_f_path_audit.log
docs/ai/ocr/evidence/p1.6.4.1/ablation_close_kernel_and_split.json
docs/ai/ocr/evidence/p1.6.4.1/build_p16_overlap_holdout.py
docs/ai/ocr/evidence/p1.6.4.1/eval_regions.py
docs/ai/ocr/evidence/p1.6.4.1/ocr_e2e_eval_after_P1.6.4.1.json
docs/ai/ocr/evidence/p1.6.4.1/ocr_e2e_eval_after_P1.6.4.1.log
docs/ai/ocr/evidence/p1.6.4.1/ocr_eval.py
docs/ai/ocr/evidence/p1.6.4.1/p16_enclosed_eval_P1.6.4_baseline.json
docs/ai/ocr/evidence/p1.6.4.1/probe_overseg_limits.py
docs/ai/ocr/evidence/p1.6.4.1/pytest_services_ocr_full.log
docs/ai/ocr/evidence/p1.6.4.1/region_eval_after_P1.6.4.1.json
docs/ai/ocr/evidence/p1.6.4.1/region_eval_after_P1.6.4.1.log
docs/ai/ocr/evidence/p1.6.5.0/probe_recognition_crop_provenance.py
docs/ai/ocr/evidence/p1.6.5.0/probe_syllable_validity_feasibility.py
docs/ai/ocr/evidence/p1.6.5.0/probe_vietocr_language_confidence.py
docs/ai/ocr/evidence/p1.6.5.1/BASELINE-FREEZE-p165.json
docs/ai/ocr/evidence/p1.6.5.1/baseline_devval_rows.jsonl
docs/ai/ocr/evidence/p1.6.5.1/baseline_devval_summary.json
docs/ai/ocr/evidence/p1.6.5.1/build_p165_vi_only.py
docs/ai/ocr/evidence/p1.6.5.1/dataset.json
docs/ai/ocr/evidence/p1.6.5.1/dataset_images.sha256
docs/ai/ocr/evidence/p1.6.5.1/dataset_validation_report.json
docs/ai/ocr/evidence/p1.6.5.1/eval_p165.py
docs/ai/ocr/evidence/p1.6.5.1/ocr_e2e_p16.json
docs/ai/ocr/evidence/p1.6.5.1/phpunit_ocr.log
docs/ai/ocr/evidence/p1.6.5.1/pytest_services_ocr.log
docs/ai/ocr/evidence/p1.6.5.1/region_eval_p16.json
docs/ai/ocr/evidence/p1.6.5.1/validate_p165.py
docs/ai/ocr/evidence/p1.6.5.2/measure_after.json
docs/ai/ocr/evidence/p1.6.5.2/measure_before.json
docs/ai/ocr/evidence/p1.6.5.2/measure_s2.py
docs/ai/ocr/evidence/p1.6.5.2/ocr_e2e_p16_after.json
docs/ai/ocr/evidence/p1.6.5.2/p165_devval_after_rows.jsonl
docs/ai/ocr/evidence/p1.6.5.2/p165_devval_after_summary.json
docs/ai/ocr/evidence/p1.6.5.2/region_eval_p16_after.json
docs/ai/ocr/evidence/p1.6.5.2/time_detector.py
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-API-CONTRACT.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-DATA-ARCHITECTURE.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-DESIGN-REVIEW-REPORT.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-IMPLEMENTATION-ROADMAP.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-LIFECYCLE-DESIGN.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-SEARCH-SUMMARY-INTEGRATION.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-SECURITY-REVIEW.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-SOURCE-AUDIT.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-TARGET-ARCHITECTURE.md
docs/ai/ocr/phase-2/CAI-OCR-PHASE2-TEST-PLAN.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-IMAGE-MUTATION-MATRIX.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-BENCHMARK-REPORT.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-CHAPTER-LOCK-REPORT.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-DATABASE-VERIFICATION.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-FINDINGS-REVIEW.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-FINDINGS.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-IMPLEMENTATION-REPORT.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-QUEUE-HARDENING-REPORT.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-SECURITY-REPORT.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2A-TEST-REPORT.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-PHASE2B-PREREQUISITES.md
docs/ai/ocr/phase-2/phase-2a/CAI-OCR-QUEUE-READINESS-REPORT.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-BULK-SUBMIT-REPORT.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-CHAPTER-LOCK-REPORT.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-FINDINGS.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-IMPLEMENTATION-REPORT.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-LIFECYCLE-REPORT.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-POLICY-REPORT.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-QUEUE-WORKER-REPORT.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-SECURITY-REPORT.md
docs/ai/ocr/phase-2/phase-2b/CAI-OCR-PHASE2B-TEST-REPORT.md
docs/ai/ocr/phase-2/phase-2b/post-verification/CAI-OCR-PHASE2B-BULK-STATUS-AUDIT.md
docs/ai/ocr/phase-2/phase-2b/post-verification/CAI-OCR-PHASE2B-DELETION-LIFECYCLE-AUDIT.md
docs/ai/ocr/phase-2/phase-2b/post-verification/CAI-OCR-PHASE2B-DOCKER-READINESS.md
docs/ai/ocr/phase-2/phase-2b/post-verification/CAI-OCR-PHASE2B-POST-VERIFICATION-REPORT.md
docs/ai/ocr/phase-2/phase-2b/post-verification/CAI-OCR-PHASE2B-REGRESSION-REPORT.md
docs/ai/ocr/phase-2/phase-2b/post-verification/CAI-OCR-PHASE2B-REMAINING-FINDINGS.md
docs/ai/ocr/phase-2/phase-2b/post-verification/CAI-OCR-PHASE2B-RETRY-VERIFICATION.md
docs/ai/ocr/phase-2c/CAI-OCR-MULTILINGUAL-ASSET-CLEANUP-REPORT.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-BENCHMARK-REPORT.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-BLANK-PAGE-REPORT.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-FINAL-REVIEW.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-INITIAL-GIT-INVENTORY.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-PREPROCESSING-REPORT.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-READING-ORDER-REPORT.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-SFX-REPORT.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-TARGET-ARCHITECTURE.md
docs/ai/ocr/phase-2c/CAI-OCR-PHASE2C-TEST-REPORT.md
docs/ai/ocr/phase-2c/CAI-OCR-VIETNAMESE-ONLY-AUDIT.md
docs/ai/ocr/phase-2c/CAI-OCR-VIETNAMESE-ONLY-MIGRATION-REPORT.md
docs/ai/ocr/phase-2c/phase-2c-1/CAI-OCR-PHASE2C1-BENCHMARK-COMPARISON.md
docs/ai/ocr/phase-2c/phase-2c-1/CAI-OCR-PHASE2C1-EXPERIMENT-DESIGN.md
docs/ai/ocr/phase-2c/phase-2c-1/CAI-OCR-PHASE2C1-FINAL-REVIEW.md
docs/ai/ocr/phase-2c/phase-2c-1/CAI-OCR-PHASE2C1-GEOMETRIC-FILTERING-RESULTS.md
docs/ai/ocr/phase-2c/phase-2c-1/CAI-OCR-PHASE2C1-RECOGNITION-VALIDATION-RESULTS.md
docs/ai/ocr/phase-2c/phase-2c-1/CAI-OCR-PHASE2C1-REGION-VERIFICATION-RESULTS.md
docs/ai/ocr/phase-2c/phase-2c-1/CAI-OCR-PHASE2C1-REGRESSION-ANALYSIS.md
docs/ai/ocr/phase-2c/phase-2c-1/CAI-OCR-PHASE2C1-SOURCE-ANALYSIS.md
docs/ai/ocr/phase-2c/phase-2c-2/CAI-OCR-PHASE2C2-ANNOTATION-GUIDE.md
docs/ai/ocr/phase-2c/phase-2c-2/CAI-OCR-PHASE2C2-DATA-ACQUISITION-PLAN.md
docs/ai/ocr/phase-2c/phase-2c-2/CAI-OCR-PHASE2C2-DATA-GOVERNANCE.md
docs/ai/ocr/phase-2c/phase-2c-2/CAI-OCR-PHASE2C2-DATASET-ACQUISITION-REPORT.md
docs/ai/ocr/phase-2c/phase-2c-2/CAI-OCR-PHASE2C2-DATASET-EXPANSION-STATUS.md
docs/ai/ocr/phase-2c/phase-2c-2/CAI-OCR-PHASE2C2-DATASET-QUALITY-VALIDATION.md
docs/ai/ocr/phase-2c/phase-2c-2/CAI-OCR-PHASE2C2-INDEPENDENT-REVIEW-PROCESS.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-API-FRONTEND-COMPATIBILITY-AUDIT.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-CACHE-AND-INVALIDATION-AUDIT.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-FINAL-REVIEW.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-JOB-CONCURRENCY-AUDIT.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-MIGRATION-ROLLBACK-STRATEGY.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-PIPELINE-DATAFLOW-AUDIT.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-READING-ORDER-PERSISTENCE-AUDIT.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-SEARCH-IMPACT-AUDIT.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-STORAGE-PERFORMANCE-ESTIMATE.md
docs/ai/ocr/phase-2c/phase-2c-3-1/CAI-OCR-PHASE2C3-1-VERSIONING-DESIGN.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-CACHE-AND-JOB-DESIGN.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-DOWNSTREAM-COMPATIBILITY.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-FINAL-REVIEW.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-HYBRID-ARCHITECTURE.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-IMPLEMENTATION-ROADMAP.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-LEGACY-COMPATIBILITY.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-MIGRATION-DESIGN.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-RAW-OCR-DATA-DESIGN.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-READING-ORDER-VERSIONING.md
docs/ai/ocr/phase-2c/phase-2c-3-2/CAI-OCR-PHASE2C3-2-SNAPSHOT-ACTIVATION-AND-ROLLBACK.md
docs/ai/ocr/phase-2c/phase-2c-3/CAI-OCR-PHASE2C3-CURRENT-PIPELINE.md
docs/ai/ocr/phase-2c/phase-2c-3/CAI-OCR-PHASE2C3-EXPERIMENT-DESIGN.md
docs/ai/ocr/phase-2c/phase-2c-3/CAI-OCR-PHASE2C3-EXPERIMENT-RESULTS.md
docs/ai/ocr/phase-2c/phase-2c-3/CAI-OCR-PHASE2C3-FINAL-REVIEW.md
docs/ai/ocr/phase-2c/phase-2c-3/CAI-OCR-PHASE2C3-READING-ORDER-ERROR-ANALYSIS.md
docs/ai/ocr/phase-2c/phase-2c-3/CAI-OCR-PHASE2C3-REGRESSION-ANALYSIS.md
docs/ai/ocr/phase-2c/phase-2c-3/CAI-OCR-PHASE2C3-SOURCE-ANALYSIS.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-ACCEPTANCE-STATUS.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-ANNOTATION-GUIDELINE.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-BASELINE-BENCHMARK.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-DATA-ACQUISITION-GUIDE.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-DATASET-COVERAGE-TRACKER.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-DATASET-EXPANSION-REPORT.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-DATASET-MANIFEST.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-FINAL-REVIEW.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-GROUND-TRUTH-REVIEW.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-INDEPENDENT-REVIEW-CHECKLIST.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-METRIC-SPECIFICATION.md
docs/ai/ocr/phase-2c/phase-2c-4a/CAI-OCR-PHASE2C-4A-TEST-REPORT.md
docs/ai/ocr/phase-2c/phase-2c-4a/evidence/OCR-001_overlay.png
docs/ai/ocr/phase-2c/phase-2c-4a/evidence/OCR-002_overlay.png
docs/ai/ocr/phase-2c/phase-2c-4a/evidence/OCR-003_overlay.png
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-BENCHMARK-PLAN.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-BLANK-PAGE-ANALYSIS.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-DATASET-AUDIT.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-ENGINE-EVALUATION.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-FALSE-POSITIVE-ANALYSIS.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-FINAL-REVIEW.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-IMPLEMENTATION-ROADMAP.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-PREPROCESSING-ANALYSIS.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-QUALITY-GAP-OVERVIEW.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-READING-ORDER-ANALYSIS.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-RESOURCE-SECURITY-AUDIT.md
docs/ai/ocr/phase-2c/quality-gap-analysis/CAI-OCR-PHASE2C-SFX-ANALYSIS.md
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/blank_sensitivity.json
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/dataset_audit.json
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/engine_stats.json
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/fp_OCR-017_detections.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/fp_OCR-018_detections.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/fp_P2A-012_detections.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/fp_trace.json
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/ro_OCR-001_hybrid_tesseract.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/ro_OCR-001_hybrid_vietocr.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/ro_OCR-002_hybrid_tesseract.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/ro_OCR-002_hybrid_vietocr.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/ro_OCR-003_hybrid_tesseract.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/ro_OCR-003_hybrid_vietocr.png
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/ro_trace.json
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/sfx_trace.json
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/tall_strip_detector.json
docs/ai/ocr/phase-2c/quality-gap-analysis/evidence/whitespace_metric.json
docs/ai/summary/CAI-AISUMMARY-IMPLEMENTATION-ROADMAP.md
docs/ai/summary/CAI-AISUMMARY-LAYOUT-POLICY-IMPACT-AND-PLAN.md
docs/ai/summary/CAI-AISUMMARY-PER-USER-BILLING-DESIGN.md
docs/ai/summary/CAI-AISUMMARY-SHARED-GENERATION-DESIGN.md
docs/ai/summary/CAI-AISUMMARY-UPDATED-QA-MATRIX.md
docs/ai/summary/CAI-OCR-BUBBLE-ONLY-SCOPE-ANALYSIS.md
```
