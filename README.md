# Leadsy Platform

Web application for map-based lead discovery, AI-assisted qualification, funnel management, and governance (see `BRD`).

## Version

Current release: **v1.52.0** — 2026-12-15

## What's New in v1.52.0 (Zero-Trust Multi-Tenant Isolation Hardening & Lark Base Sync Engine)

- **Zero-Trust Multi-Tenant Data Isolation (Phase 1 – Phase 4):**
  - *Strict Registered-Email Membership Mandate* — Bahkan SaaS Platform Super Administrator tidak dapat melihat data operasional tenant, mengekspor data, mengakses log audit tenant, mereset password pengguna tenant, maupun melakukan *impersonate* kecuali email login yang digunakan terdaftar aktif pada tenant tersebut (`User::hasRegisteredEmailInTenant()`, `IdentifyTenant`, `PlatformAdminController`, `AuditLogController`, `SessionManagementController`).
  - *Fail-Closed Tenant Context (`TenantContext::requireTenantId`)* — Menghapus seluruh fallback berbahaya `tenant_id ?? 1` di controller & service (`DocumentNumberingController`, `LeadOrderToCashController`, `LeadGeneratorNewsletterController`, `O2CSettingsController`, `PsBastService`), memblokir mutasi lintas tenant maupun template global, serta memastikan pembersihan `TenantContext` di blok `finally` pada setiap request.
  - *100% Tenant Model Scoping Coverage* — Menambahkan trait `BelongsToTenant` ke 24 model milik tenant (Integrations, Lark Base, KPI/Revenue Targets, Sales Cadences, Lead Intelligence, Qualification Workflows, Document Number Sequences, WhatsApp Rules, AI Usage Logs) dengan prioritas konfigurasi spesifik tenant sebelum fallback template global read-only.
  - *Explicit Multi-Tenant Membership (`tenant_memberships`)* — Skema tabel non-destruktif untuk pemberian dan pencabutan akses lintas tenant secara eksplisit tanpa melonggarkan keunikan email pengguna, disertai penyesuaian UI Platform Admin (`/admin/tenants` dan `/admin/tenants/[id]`) dengan banner isolasi Zero-Trust.
  - *Automated CI Security Regression Gate (`MultiTenantZeroTrustAuditTest`)* — Test otomatis pada CI pipeline yang memverifikasi seluruh model bertabel `tenant_id`, nol fallback `tenant_id ?? 1`, serta skenario pemberian & pencabutan `tenant_memberships`.
  - *Safe Non-Destructive Backfill & PostgreSQL RLS Session Context* — Migrasi backfill aman untuk baris anak bertenant `NULL`, sinkronisasi GUC PostgreSQL `app.current_tenant_id` via `TenantDatabaseContextService`, dan fungsi SQL `app_current_tenant_id()` sebagai fondasi PostgreSQL Row-Level Security (RLS).

- **Lark Base Bidirectional Pull & Push Engine:**
  - Memperbaiki sinkronisasi Pull & Push Lark Base (batch upsert/update, pemetaan field kompleks, manajemen token, serta isolasi penuh per tenant).

## What's New in v1.51.0 (Company News & Business Signals Intelligence, Navigation Auto-Healing & Brand Favicon)

- **Company News & Business Signals Intelligence (`/leads/[id]` &gt; News &amp; Signals Tab):**
  - *Multi-Engine News Discovery Pipeline* — Mengintegrasikan pencarian berita sekuensial cerdas (Serper Google News, Tavily AI News, Custom Endpoint, dan AI Web Search dengan Google Search Grounding) untuk menemukan publikasi media terkini tentang perusahaan prospek.
  - *Automated Business Signals Extraction* — Mengekstraksi sinyal pertumbuhan &amp; ekspansi, risiko operasional, pergantian kepemimpinan, aksi korporasi (M&amp;A), dan pendanaan dari berita riil.
  - *Product Master Catalog Matching* — Memetakan setiap peluang bisnis prospek secara otomatis ke data produk aktif di tabel `products` (Zero Hardcoding) lengkap dengan rekomendasi tindakan untuk sales rep.
  - *Strategic Pitching Angles &amp; Pre-Meeting Brief Push* — Merumuskan sudut penawaran bernilai tinggi, kalimat pembuka (*icebreaker*), serta tombol *"Terapkan ke Pre-Meeting Brief"* untuk menyematkan konteks berita ke lembar persiapan rapat secara instan.
  - *Strategic Discovery Questions* — Pertanyaan terarah untuk diajukan saat meeting guna menggali kebutuhan operasional prospek yang dipicu oleh peristiwa berita.
  - *Verified News Feed with Provenance* — Feed artikel berita terverifikasi dengan skor relevansi, skor reliabilitas media, tautan langsung ke sumber asli penerbit, serta opsi sembunyikan/pulihkan artikel.

- **Client Runtime Navigation Stability &amp; Error #310 Auto-Healing:**
  - *Auto-Heal Recovery Mechanism (`frontend/app/error.tsx`)* — Mendeteksi desinkronisasi hook count React 19 saat perpindahan halaman (*concurrent route transition*) dan mengeksekusi `reset()` secara otomatis sehingga pengguna tidak terganggu oleh dialog error.
  - *Stable Fiber Reconciliation Keys* — Menyematkan key stabil pada seluruh cabang kondisional di `template.tsx` dan tab Lead Detail (`OverviewTab`, `ContactsTab`, `NewsAndSignalsTab`, `IntelligenceTab`, dll.) untuk mencegah tabrakan array hook React fiber.
  - *Localized Enterprise Error Copy* — Menggantikan pesan teknis minified dengan pesan yang ramah dan opsi pemulihan tampilan dalam satu klik.

- **Official Leadsy Favicon &amp; Application Branding:**
  - *Crisp Multi-Resolution Favicon Suite* — Menghasilkan aset favicon lengkap (`favicon.ico`, `favicon-16x16.png`, `favicon-32x32.png`, `icon-192.png`, `icon-512.png`, `apple-touch-icon.png`) berlatar transparan dari `leadsy-logo.png`.
  - Mengeliminasi ikon segitiga default Next.js/Vercel pada tab peramban web browser.

- **Search &amp; PIC Discovery Connection Auto-Persistence:**
  - *Instant Credential Persistence* — Pengujian koneksi mesin pencari di Settings &gt; Integrations &gt; Search &amp; PIC Discovery yang berhasil kini otomatis tersimpan dan aktif di database (`integration_configs`).
  - *Actionable Guidance in Add Contact Modal* — Menggantikan pesan error generik *"Failed to perform deep search"* dengan pesan informatif dan tombol langsung menuju pengaturan mesin pencari.

## What's New in v1.50.0 (Enterprise Audit Trail & Live Active Sessions Management)

- **Comprehensive Multi-Tenant & SaaS Platform Audit Trail (`/audit-logs` & `/admin/audit-logs`):**
  - *Strict Multi-Tenant Isolation* — Memisahkan jejak audit organisasi/tenant (`/audit-logs` dan `/settings/audit-logs`) dengan platform SaaS Superadmin (`/admin/audit-logs`). Tenant hanya dapat melihat aktivitas organisasinya sendiri, sementara Superadmin dapat memantau jejak lintas tenant secara global lengkap dengan filter dropdown per tenant.
  - *Enriched Actor & Telemetry Capture* — Menangkap detail lengkap pelaku (`actor_name`, `actor_email`, `actor_role`, avatar, organisasi), telemetri perangkat (`device_type`, `browser`, `os`), serta endpoint HTTP route dan request method.
  - *Cloudflare Edge GeoIP Integration* — Menangkap lokasi geografis pengguna secara akurat (Kota, Negara, Kode ISO, Bendera emoji, dan Alamat IP) dari header Cloudflare edge (`CF-Connecting-IP`, `CF-IPCountry`, `CF-IPCity`, `CF-Region`) dengan fallback cerdas untuk lingkungan lokal/dev.
  - *Risk Assessment Engine* — Mengklasifikasikan setiap aksi ke dalam 4 tingkat risiko: `Critical` 🔴 (kegagalan login, akses ditolak, terminasi sesi, impersonasi), `High` 🟠 (ubah password, reset 2FA, perubahan role, ekspor data), `Medium` 🟡 (update user, konfigurasi integrasi), dan `Low` ⚪ (operasi rutin).
  - *Interactive Payload Changes Inspector* — Dialog modal inspektur payload audit untuk membandingkan secara visual nilai data sebelum (*Before*) dan sesudah (*After*) perubahan terjadi.
  - *Export Audit Trail Enriched* — Unduh jejak audit berformat TXT dan XLSX/CSV lengkap dengan kolom metadata aktor, risiko, dan telemetri lokasi.

- **Active Sessions & Live Device Governance (`/settings/sessions`):**
  - *Live Session Monitoring* — Konsol interaktif bagi Administrator Tenant untuk melihat siapa saja anggota tim yang saat ini sedang login atau memiliki sesi berjalan ke Leadsy.
  - *Active vs. Idle State Detection* — Indikator status live sesi dengan pulse visual: 🟢 Aktif (&lt; 15 menit aktivitas) atau 🟡 Idle (&ge; 15 menit tanpa aktivitas) dengan perhitungan menit inaktif yang akurat.
  - *Current Device Protection* — Penanda otomatis *"Perangkat Ini"* pada sesi browser saat ini untuk mencegah pemutusan sesi sendiri secara tidak sengaja.
  - *Remote Force Logout* — Opsi terminasi langsung (*remote logout*) untuk sesi spesifik yang mencurigakan atau perangkat yang tertinggal.
  - *Bulk Purge Idle Sessions* — Tombol *"Logout Sesi Idle"* untuk membersihkan seluruh sesi tim yang tertidur secara massal dengan konfirmasi dialog aman.
  - *Sanctum Session Telemetry Engine* — Integrasi mulus pada model `PersonalAccessToken` dan middleware `EnforceSessionTimeout` yang mencatat telemetri login awal serta memperbarui waktu keaktifan secara periodik tanpa membebani performa database.

## What's New in v1.49.0 (Multi-Sheet Excel & AI Intelligence Export Engine)

- **Enterprise Leads Export Console & Multi-Sheet Architecture:**
  - *Interactive Export Modal (`frontend/components/leads/modals/ExportLeadsModal.tsx`)* — Dialog ekspor data leads pada `/leads` dengan selektor cakupan (Data Sesuai Filter vs Semua Data Leads tanpa filter) dan selektor format berkas.
  - *Multi-Sheet Excel Workbook (.xlsx)* — Ekspor 1 file Excel komprehensif yang membagi data menjadi 4 tab terstruktur:
    - `Master Leads`: Identitas perusahaan, brand, industri, kategori, alamat, kontak kantor, owner, finansial, status stage & duplikasi.
    - `AI Intelligence`: Lead score (0-100), grade kualifikasi BANT, detail budget/authority/needs/timeline, AI profiling model bisnis, product fit %, rekomendasi pendekatan, risiko, dan pertanyaan BANTC AI.
    - `Contact Persons`: Seluruh PIC, title jabatan, departemen, no. WA/HP, email terverifikasi, status primary & decision maker.
    - `Riwayat Notulen`: Log aktivitas meeting/kunjungan lengkap dengan intisari rangkuman AI dari transkrip rapat.
  - *Customizable Entity Checkboxes* — Fleksibilitas memilih sheet yang ingin disertakan sebelum berkas dibuat.
  - *Enhanced CSV Flat Stream* — Pilihan ekspor CSV dengan agregasi primary contact dan metrik BANTC AI untuk kompatibilitas integrasi BI.
  - *Search Filter Database Fix* — Mengeliminasi referensi kolom `legal_name` pada PostgreSQL `leads` table query filter.

## What's New in v1.48.0 (First-Time Lead AI Analyzing Screen & Live Worker Telemetry)

- **AI Intelligence Processing Suite on Lead Detail (`/leads/[id]`):**
  - *Dedicated First-Time AI Processing Screen* (`frontend/components/leads/AiLeadAnalyzingScreen.tsx`) — Menggantikan spinner loading generik dengan layar analisis komprehensif saat worker sedang memproses intelijen lead pertama kali (`enrichment_status === 'running'`).
  - *4-Stage Stepper Pipeline* — Menampilkan 4 tahapan eksekusi: Verifikasi Geospasial, Taksonomi Sektoral (#LOB), ICP Product-Fit Matching, dan Kalkulasi Skor Kualifikasi BANTC.
  - *Live Telemetry Terminal Stream* — Panel konsol miniatur bergaya dark terminal yang memvisualisasikan log eksekusi worker antrean secara transparan.
  - *Background Auto-Polling (2.5s)* — Sinkronisasi otomatis data terbaru dari server hingga proses selesai dengan transisi halus ke halaman utama profil lead, serta tombol darurat *"Lihat Data Mentah"* untuk kebutuhan mendesak.

## What's New in v1.47.0 (Enterprise Security Hardening & Client Data Privacy Shield)

- **Enterprise Security Hardening & Perimeter Defense (SecureScope Pen-Test Remediation):**
  - *Hardened Content Security Policy (CSP)* (`frontend/next.config.ts` & Laravel Middleware) — Menegakkan batas eksekusi origin skrip, aset visual, koneksi API, dan melarang framing dari domain eksternal (`frame-ancestors 'self'`) guna mengeliminasi celah XSS dan pembocoran data.
  - *HSTS Preload, Clickjacking & MIME Guards* — Header `Strict-Transport-Security` (2 tahun + preload), `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, serta `Referrer-Policy: strict-origin-when-cross-origin`.
  - *Server Identity Token Masking* (`backend/app/Http/Middleware/ApplySecurityHeaders.php`) — Menyuntikkan enterprise headers secara seragam pada seluruh respons HTTP/API serta menyembunyikan header `X-Powered-By` dan versi server.
- **Client-Side Privacy & Data Loss Prevention Shield (SEC-DLP-001):**
  - *Dynamic Forensics Watermark* (`frontend/components/security/PrivacyShield.tsx`) — Menampilkan watermark transparan di layar `AppShell` dan `PlatformShell` yang mencantumkan nama user, email, dan timestamp dinamis untuk melacak asal screenshot maupun foto ponsel.
  - *Anti-Inspect & Developer Tools Deterrent* — Menghalangi kombinasi tombol pintas inspect element (`F12`, `Cmd+Opt+I`, `Ctrl+Shift+I`, `Ctrl+U`) dan klik kanan pada layout aplikasi.
  - *Anti-Print Document Protection* (`frontend/app/globals.css`) — Mematikan kemampuan cetak/ekspor halaman web ke format PDF (*Print to PDF*).

## What's New in v1.46.0 (Full Installable PWA & Customer Workspace Mobile Ergonomics)

- **Full Installable Progressive Web App (PWA) Engine:**
  - *Standardized Web App Manifest* (`frontend/app/manifest.ts`) — Konfigurasi PWA standalone dengan 4 shortcut cepat (*Dashboard, Leads, Map, Inbox*), orientasi *portrait-primary*, dan ikon aplikasi multi-resolusi.
  - *Tenant-Safe Service Worker* (`frontend/public/sw.js`) — Caching shell statis dan dokumen navigasi secara *network-first* dengan fallback layar offline (`/offline`). Request `/api/*` dan `/storage/*` secara mutlak di-bypass untuk mencegah cross-tenant auth data leak.
  - *Unified PWA Installation Flow* (`frontend/lib/pwa/pwa-context.tsx`) — Modal panduan instalasi native di Chromium/Android dan instruksi 3 langkah Safari iOS (*Add to Home Screen*) yang dapat diakses langsung dari drawer mobile maupun user menu.

- **Customer Workspace Mobile Architecture & Ergonomics (AppShell & Core Modules):**
  - *Hybrid Native Mobile Navigation* (`frontend/components/layout/app-shell.tsx`) — 5-item Bottom Tab Bar (*Dashboard, Leads, Map, Inbox, Menu*) dengan dukungan safe area (`pb-safe`) dan Slide-Over Drawer pada layar `< lg`.
  - *Responsive Global Command Search* (`frontend/components/layout/GlobalSearch.tsx`) — Menggantikan search bar desktop yang lebar dengan modal command palette ringkas satu sentuhan di layar ponsel.
  - *Omnichannel Inbox Mobile Master-Detail* (`frontend/app/inbox/page.tsx`) — Memisahkan daftar percakapan dan stream chat/email menjadi alur satu layar penuh dengan tombol kembali (`←`) serta slide-over drawer intelijen CRM.
  - *Leads Mobile Card Matrix* (`frontend/app/leads/LeadsPageContent.tsx` & `/leads/[id]`) — Menampilkan kartu prospek mobile yang efisien tanpa horizontal scrolling tabel, serta header detail yang adaptif.
  - *Map & Territory Discovery Drawer Overlay* (`frontend/app/map/page.tsx`) — Panel pencarian radius dan hasil prospek kini menjadi overlay drawer di layar sentuh ponsel/tablet, membebaskan kanvas Google Maps.

## What's New in v1.45.0 (Multi-Tenant Vertical Taxonomy, Technogym #LOB Matrix & 3D Industry Newsletter)

- **Multi-Tenant Taxonomy & Vertical Blueprint Engine (TAX-001):**
  - *Zero-Disruption Tenant Isolation* (`ScopesTaxonomyToTenant` & `2026_11_05_101500_upgrade_taxonomy_multi_tenant_and_newsletter_category.php`) — Menambahkan dukungan `tenant_id` pada `industries`, `sub_industries`, dan `business_categories` tanpa mengubah ID data operasional existing (`tenant_id IS NULL`), memungkinkan setiap tenant menjalankan struktur market masing-masing secara independen.
  - *Parent-Linked Business Categories & Channel Roles* (`BusinessCategory`) — Menghubungkan `business_categories` ke `industry_id` (atau *Universal*) lengkap dengan kode resmi `#LOB` (`code`), definisi (`description`), serta `channel_role` (`direct_b2b`, `direct_b2c`, `partner_influencer`, `indirect_contract`).
  - *Vertical Preset Provisioner (`VerticalTaxonomyPresetService` & `TaxonomyPresetModal`)* — Menyediakan preset siap pakai untuk **Wellness, Fitness & Commercial Equipment (Technogym Matrix)** (5 Segmen `H&R`, `HCP`, `CLUBS`, `HOME`, `OTHER`, 24 Sub-Industri proyek, 19 `#LOB` kode `100`–`906`, serta opsional 9 lini produk *Artis, Excite Live, Skill Line, Biostrength/REV, Selection, Pure Strength, Personal Line, Home Wellness, MyWellness Digital*) maupun **Enterprise B2B & Technology**.
  - *Cascading CRM Forms & Adaptive AI Qualification* — Dropdown Business Category pada Create/Edit Lead otomatis menyaring `#LOB` sesuai Industry terpilih dan menampilkan panduan kontekstual untuk segmen *Private / B2C* maupun *Partner / Influencer* (Arsitek, Desainer Interior, Personal Trainer).

- **3D Industry · Sub-Industry · Business Category Intelligence Newsletter (LG-NEWS-002):**
  - *3-Dimensional News Discovery & Caching* (`IndustryNewsSyncService` & `LeadGeneratorNewsletterController`) — Memungkinkan pencarian, sinkronisasi RSS/Web, pemfilteran telemetri, dan direktori entitas pada `/lead-generator/newsletter` secara spesifik berdasarkan kombinasi **Industry + Sub-Industry + Business Category (`#LOB`)**.
  - *Precision Lead Conversion* (`NewsEntityToLeadService`) — Menyertakan `industry_id`, `sub_industry_id`, dan `business_category_id` secara otomatis saat mengonversi entitas berita menjadi Lead baru di CRM.

## What's New in v1.44.0 (AI Deep Profile Persistence, Relational Multi-Site Locations & Presales Playbook UI)

- **Firmographic Scalar Schema & Relational Multi-Site Footprint (AI-PROF-002):**
  - *5 New Scalar Columns on `leads`* (`2026_11_04_212500_add_profiling_fields_and_office_locations_to_leads.php`) — Menambahkan kolom `legal_name`, `ownership_type`, `year_established`, `operational_scope`, dan `whatsapp` ke tabel `leads` agar atribut korporasi dapat dicari dan diedit langsung tanpa membongkar JSON.
  - *Relational `lead_office_locations` Table* (`backend/app/Models/LeadOfficeLocation.php`) — Menyimpan daftar Kantor Pusat (HQ), Cabang, Pabrik (*Plant/Factory*), dan Gudang secara relasional per Lead, memisahkan entri `ai_profiling` dari entri `manual` agar data input tim Sales tidak pernah tertimpa saat riset ulang.
  - *Unified Hydration Engine* (`AiLeadProfilingService::hydrateLeadFromProfile`) — Menjamin hasil klik *Apply Profiling Data* pada Create/Edit Lead maupun *Background Enrichment* menyimpan `ai_profile_json`, `customer_story`, `branch_count`, menautkan `ai_generated_outputs.entity_id`, serta meng-hydrate hipotesis awal (`ai_suggested`) ke `lead_discovery_records` dan `lead_bantc_question_guides` tanpa menimpa fakta tervalidasi.

- **Contextual Lead Detail Intelligence UI (`/leads/[id]`):**
  - *Overview Tab Upgrade* (`frontend/components/leads/tabs/OverviewTab.tsx`) — Menampilkan atribut legalitas/kepemilikan, kartu *Business Operations & Multi-Site Footprint*, serta manajemen tambah/hapus lokasi kantor & pabrik secara interaktif.
  - *AI Deep Profile & Presales Playbook Card* (`frontend/components/leads/AiDeepProfileSection.tsx` pada `IntelligenceTab.tsx`) — Menyajikan *Presales Solution Architecture Perspective*, 4 kuadran taktis (*Departments to Approach, Pain Points, Potential Needs & Solution Angles, Discovery Questions*), panel *Discrepancies & Verified Web Sources*, serta tombol 1-klik *Run/Refresh AI Deep Profiling* dan *Sync to Discovery & BANTC*.
  - *Pre-Meeting Brief Auto-Prefill & Prompt Enrichment* (`PreMeetingBriefTab.tsx` & `PreMeetingBriefService.php`) — Menyediakan tombol *Prefill from AI Profile* pada form pembuatan brief dan menyuntikkan konteks `ai_profile_json` + `officeLocations` ke prompt generator AI.

## What's New in v1.43.0 (Industry Intelligence Newsletter, Entity Radar & SSO/Runtime Hardening)

- **Industry Intelligence Newsletter & Entity Radar (LG-NEWS-001):**
  - *DB-Cached Industry Editions* (`backend/app/Services/News/IndustryNewsSyncService.php` & `GoogleNewsRssClient.php`) — Mengumpulkan berita bisnis & korporasi berdasarkan sektor `Industry` dan `SubIndustry` melalui kombinasi Google News RSS dan `WebSearchManager`, lalu mengarsipkannya secara permanen ke PostgreSQL (`industry_news_articles`, `industry_news_entities`, `industry_news_sync_logs`) agar akses berikutnya instan tanpa membebani kuota pencarian ulang.
  - *Hybrid AI & Deterministic Entity Extraction* (`industry_news_extraction`) — Mengekstrak entitas perusahaan (`PT`, `Tbk`, `Group`, `Corp`) dan brand komersial beserta klasifikasi sinyal bisnis (*Expansion, Investment, Partnership, Digital Initiative, Project/Tender, Leadership*) lengkap dengan *fallback* deterministik jika kuota AI sedang tidak tersedia.
  - *Editorial Anti-"AI Slop" Briefing Workspace* (`frontend/app/lead-generator/newsletter/page.tsx`) — Antarmuka bergaya *market intelligence wire* dengan 4 blok header telemetri terstruktur (*Indexed Coverage, Tagged Entities, Net-New Prospects, Pipeline Mentions*), bar distribusi sinyal pasar interaktif, serta dua mode tampilan (`Briefing Wire` & `Detected Entities` matrix).
  - *Live CRM Cross-Matching & 1-Click / Batch Convert to Lead* (`backend/app/Services/News/NewsEntityToLeadService.php`) — Mencocokkan entitas berita secara otomatis terhadap database `leads` aktif dan menyediakan konversi langsung (tunggal maupun massal) menjadi Lead baru (`Source: News Intelligence`, `Channel: Industry Newsletter`) lengkap dengan riwayat konteks artikel berita di timeline Lead.

- **Lark SSO Global Email Reconciliation & K3s Stability:**
  - *Global Email Lookup on Lark SSO* (`backend/app/Services/Lark/LarkSsoService.php`) — Menangani akun user yang sudah terdaftar dengan `tenant_id IS NULL` agar otomatis tertaut saat login via Lark SSO tanpa memicu error PostgreSQL `users_email_unique`.
  - *Transparent AI Profiling Error Diagnostics* (`frontend/components/leads/AiProfilingPanel.tsx`) — Menampilkan pesan diagnostik asli dari provider AI ketika terjadi kendala kuota/saldo atau koneksi.
  - *K3s Frontend Pod Memory Allocation* (`k8s/leadsy-prod-frontend.yaml`) — Menaikkan alokasi memori container Next.js SSR ke `1Gi` untuk mencegah terminasi `OOMKilled (ExitCode: 137)`.
 
## What's New in v1.42.0 (Help Center & LMS, Motion UI Skill, Enterprise Audit & UAT Matrix)

- **Interactive Help Center & Learning Management System (LMS-001):**
  - *Full Help Center Portal* (`frontend/app/help/page.tsx`) — Portal panduan interaktif berstandar Lark Help Center dengan 7 Jalur Pembelajaran (*Learning Tracks*), 30+ modul panduan lintas departemen, pencarian instan, dan filter peran.
  - *LMS Curriculum Progress Tracker* (`HelpLmsProgress`) — Pelacakan progres belajar mandiri pengguna dengan penyimpanan status lokal (Local Storage) dan badge kelulusan *Certified*.
  - *Interactive Article & FAQ Reader* (`frontend/components/help/HelpArticleModal.tsx`) — Modal pembaca panduan step-by-step dengan tips praktis, FAQ, penanda selesai, dan fitur salin tautan artikel.

- **Motion UI Skill & Interaction Design Engine (SKILL-MOTION):**
  - *Motion UI Skill Guide* (`.agents/skills/motion-ui/SKILL.md`) — Standar rekayasa animasi mikro-interaksi, kurva deselerasi natural (*Raycast/Apple cubic-bezier*), transisi layout tanpa layout-shift (CLS = 0), dan kepatuhan aksesibilitas *reduced-motion*.

- **Landing Page Evolution & Direct LMS CTAs (LANDING-002):**
  - *Direct Help Center Navigation* (`LandingNavbar.tsx` & `LandingHero.tsx`) — Tombol "Pusat Bantuan & LMS" di navbar desktop, mobile drawer, dan tombol aksi utama di hero section.
  - *Cross-Department Positioning Copy* — Menampilkan Leadsy sebagai platform Revenue & Delivery Lifecycle satu pintu untuk 5 divisi (Sales, Solution Architect, Project Manager, Finance, Customer Success).

- **Comprehensive Functional Audit & Complete UAT Test Suite:**
  - *Enterprise Audit Report* (`docs/audit/enterprise-system-comprehensive-audit-report.md`) — Dokumentasi komprehensif audit fungsional, arsitektural, skema basis data, dan kesiapan produksi seluruh subsistem.
  - *Full-Coverage UAT Matrix* (`docs/testing/enterprise-user-acceptance-testing-uat-matrix.md`) — 32 skenario pengujian menyeluruh (TC-001 s/d TC-032) dengan langkah detail, kriteria penerimaan, dan formulir Berita Acara Penerimaan (Sign-off Acceptance Form).

## What's New in v1.41.0 (The Closed-Loop Cross-Department Unification)

- **Automated Milestone Invoicing from Signed BAST (FIN-001):**
  - *Commercial Invoices & Tax Engine* (`backend/app/Services/Finance/CommercialInvoiceService.php`) — Otomatisasi penerbitan faktur tagihan komersial resmi dari dokumen Berita Acara Serah Terima (BAST) dengan kalkulasi termin (DP 30%, BAST UAT 50%, BAST Final 20%), kode pajak PPN 11%, dan pemotongan PPh 23.
  - *Printable Official Invoice Streamer* (`backend/resources/views/reports/commercial-invoice.blade.php`) — Generator PDF Faktur Penagihan resmi ber-watermark kriptografis PSrE lengkap dengan rincian rekening bank Mandiri dan disposisi inline browser.
  - *Invoices Management Console* (`frontend/components/invoices/InvoicesListCard.tsx` & `GenerateInvoiceModal.tsx`) — Terpasang di Revenue Tab untuk pencatatan pembayaran instan (`paid`, `partially_paid`) dan monitoring piutang berjalan (*outstanding revenue*).

- **Cross-Department Real-Time Handover Dispatcher (NOTIF-001):**
  - *Enterprise Alert Engine* (`backend/app/Services/Notification/CrossDepartmentNotificationService.php`) — Mengalirkan notifikasi real-time ke Lark Interactive Card dan WhatsApp saat serah terima antar divisi: BAST selesai ➡️ alert ke Finance; SOW selesai ➡️ alert ke Project Manager; SLA Breach ➡️ alert eskalasi ke Sales Manager; Proyek selesai ➡️ alert ke Customer Success.

- **SOW Deliverables to Project Plan Auto-Converter (DELIV-002):**
  - *Instant WBS Generator* (`POST /api/professional-services/documents/{id}/convert-to-project-plan`) — Mengonversi daftar deliverable, alokasi hari kerja (*mandays*), dan role engineer dari dokumen SOW langsung menjadi `PsProjectPlan` dan `PsProjectTask` pada visualisasi Gantt Project Manager tanpa input ulang manual.

- **Role-Based Perspective Switcher on Deal Workspace (UI-ROLE-001):**
  - *Contextual Workspace Selector* (`frontend/components/leads/RolePerspectiveSwitcher.tsx`) — Quick-toggle selector sudut pandang di header lead untuk 5 peran enterprise: **Sales & Commercial**, **Solution Architect**, **Project Delivery (PM)**, **Finance & Accounting**, dan **Customer Success**.

## What's New in v1.40.0 (Delivery SOW/BAST Previewer, RevOps Duplication Console, AI Bundling & SLA Escalation Daemon)

- **Automated SOW & BAST Document Previewer & Sign Flow (DOC-001):**
  - *Interactive Document Generator* (`frontend/components/professional-services/GenerateSowBastModal.tsx`) — Modal 1-klik untuk menyusun dokumen Statement of Work (SOW) dan Berita Acara Serah Terima (BAST) dengan opsi rincian komersial, subtask breakdown, dan klausul garansi/appendix.
  - *PDF Stream & Download API* (`GET /api/professional-services/documents/{id}/download`) — Endpoint streaming file PDF resmi dengan header inline preview dan nama file yang disanitasi.
  - *Seamless PSrE Digital Sign Trigger* — Tombol integrasi langsung menuju flow tanda tangan digital bersertifikasi hukum (PrivyID/VIDA).

- **Global Duplicate Detection & Bulk Merge Console (LG-003):**
  - *Enterprise RevOps Console* (`frontend/components/leads/modals/GlobalDuplicateConsoleModal.tsx`) — Antarmuka agregat untuk memindai seluruh cluster duplikat (domain, telepon, dan kesamaan nama perusahaan) di seluruh database tenant.
  - *Summary Telemetry & Cluster Matrix* (`GET /api/leads-duplicates/summary`) — Mengembalikan ringkasan kelompok entitas duplikat dengan skor keyakinan dan jumlah kontak terkait.
  - *Direct Access Toolbar* — Tombol akses cepat *"Konsol Duplikat"* terpasang di toolbar utama halaman Leads (`/leads`).

- **AI Smart Product Bundling & Margin Optimizer (AI-003):**
  - *Bundling Recommendation Service* (`backend/app/Services/Revenue/ProductBundlingRecommendationService.php`) — Mensintesis kebutuhan solusi prospek dan menyusun paket bundling komplementer (Core Platform + Professional Services Implementation + Support).
  - *Dynamic Margin Simulator* (`frontend/components/leads/SmartProductBundlingCard.tsx`) — Menghitung harga katalog, diskon bundling terpadu (12%), estimasi COGS, dan persentase gross margin sehat secara real-time.
  - *Copyable Value Proposition Pitch* — Menghasilkan panduan argumentasi pitching terstruktur untuk sales rep sebelum negosiasi.

- **Enterprise SLA Breach & Automatic Escalation Daemon (OPS-004):**
  - *Artisan Inspection Daemon* (`leadsy:check-sla-breaches`) — Job background terjadwal yang memindai deal mengendap (draft quotation > 3 hari tanpa dikirim, follow-up overdue > 24 jam) setiap jam tanpa overlap.
  - *Automated Escalation Logging* — Mencatat aktivitas peringatan eskalasi resmi `[SLA BREACH]` pada riwayat timeline lead untuk perhatian pimpinan sales.

## What's New in v1.39.0 (Lead Workspace Modularization Phase 3, Deduplication Merge Engine & AI Next Best Actions)

- **Lead Workspace Modularization Phase 3 (UX-004 Phase 3):**
  - *DeliveryWorkspaceTab Component* (`frontend/components/leads/tabs/DeliveryWorkspaceTab.tsx`) — Decoupled the 4 remaining inline delivery workspace tabs (`team`, `orders`, `professional services`, `projects`) into a unified, lazy-safe component container.
  - *RecordOutcomeModal Component* (`frontend/components/leads/modals/RecordOutcomeModal.tsx`) — Encapsulated outcome recording logic, product assignment, sales type, deal sizing with `useNumberFormat`, and win/loss feedback notes.
  - *ResolveConflictModal Component* (`frontend/components/leads/modals/ResolveConflictModal.tsx`) — Encapsulated field conflict auditor resolution with override types, values, and mandatory justification logging.
  - *Code Slimming* — Shrunk `frontend/app/leads/[id]/page.tsx` further down to ~2,590 lines (eliminating more than 1,000 lines across modularization phases).

- **Lead Deduplication Review & Merge Engine (LG-002):**
  - *Multi-Criteria Candidate Detection* (`backend/app/Services/DeduplicationService.php`) — Intelligent detection of duplicate lead candidates across website domains, exact/fuzzy company names, normalized phone suffixes, and corporate emails with confidence match scoring.
  - *Field-Level Consolidation & Reparenting* — Atomically consolidates contacts, activity histories, transcripts, quotations, sales orders, and outcome records to the primary lead inside a database transaction, while gracefully handling primary contact flags and soft-deleting the secondary lead with `merged` status.
  - *Interactive Merge Modal* (`frontend/components/leads/modals/MergeLeadModal.tsx`) — Side-by-side comparison UI with match reasoning badges, field-level override selection (Website, Phone, Email, Address), relation count telemetry, and safety confirmation safeguards.
  - *Accessible Entrypoints* — Direct "Deduplikasi & Merge" action button integrated into the Lead Detail header and Overview workspace.

- **AI Next Best Action Recommendations Engine (LI-002):**
  - *Multi-Dimensional Revenue Intelligence Service* (`backend/app/Services/Revenue/LeadNextBestActionService.php`) — Synthesizes BANTC qualification gaps (missing Authority/Budget/Timeline), deal slippage risks (inactivity > 7 days, overdue follow-ups), presales readiness (uncreated strategic briefs for high-score leads), and cadence coverage.
  - *Prioritized Action Telemetry* (`GET /api/leads/{lead}/next-best-actions`) — Outputs categorized actions (`urgent`, `high`, `medium`, `low`) with potential impact percentages, clear AI reasoning, and direct action triggers.
  - *High-Craft NextBestActionPanel* (`frontend/components/leads/NextBestActionPanel.tsx`) — Modern actionable recommendation cards embedded directly on the Lead Overview dashboard with one-click navigation to BANTC guides, cadence enrollments, and activity recorders.

## What's New in v1.38.0 (Lead Workspace Modularization Phase 2 & Real-Time SSE AI Screening Telemetry)

- **Lead Workspace Modularization Phase 2 (UX-004 Phase 2):**
  - *OverviewTab Component* (`frontend/components/leads/tabs/OverviewTab.tsx`) — Decoupled 376 lines covering company profile, key contacts, deal pipeline, presales discovery readiness, account team, follow-up timelines, corporate hierarchy, and Google Maps location preview into a dedicated component.
  - *RevenueTab Component* (`frontend/components/leads/tabs/RevenueTab.tsx`) — Decoupled 380 lines covering revenue intelligence, ICP match analytics, conversion probability, prescriptive recommendations, revenue gate check, and product revenue history.
  - *916 Lines Eliminated from Page View* — Shrunk `frontend/app/leads/[id]/page.tsx` from 3,645 down to 2,729 lines, drastically improving React render efficiency and code maintainability.

- **Real-Time Server-Sent Events (SSE) AI Screening Stream (PERF-001):**
  - *Multi-Tenant Access Authorization* — Replaced restrictive superadmin-only gates on single lead screening (`dispatchSingle`, `statusSingle`, `streamSingle`, `screenSingle`) with multi-tenant boundary checks (`authorizeLeadAccess`), enabling tenant sales reps and account managers to trigger and monitor AI evaluations seamlessly.
  - *8-Stage Real-Time Telemetry* — Instrumented all 8 sequential AI screening stages (`profiling_and_enrichment`, `company_verification`, `icp_and_solution_matching`, `lead_scoring`, `lead_analysis`, `bantc_gatekeeper_qualification`, `product_matching`, `bantc_question_generation`) to emit live stage progress (`stage_number`, `total_stages`, `stage_label`) to Redis cache and HTTP SSE streams.
  - *Adaptive Frontend Feedback* — Enhanced `aiScreeningPipeline.ts`, `IntelligenceTab.tsx`, `PreMeetingScreeningModal.tsx`, and `ai-testing-console/page.tsx` with live stage labels ("Stage 2/8: Company Legal & Domain Verification..."), eliminating arbitrary polling delays and providing transparent pipeline visibility.

## What's New in v1.37.0 (Purge Deprecated Root Mirrors, K3s Staging Pipeline & Cadence Scheduler Engine)

- **Root Compatibility Mirror Purge (ARCH-001):**
  - *Permanent Deprecation Cleanup* — Completely removed 57 legacy mirror files across `app/`, `components/`, `lib/`, `store/`, and `types/` as well as obsolete root build configurations (`next.config.ts`, `postcss.config.mjs`, `eslint.config.mjs`, `components.json`, `tsconfig.json`, `Dockerfile`, `docker-entrypoint.sh`).
  - *Consolidated SSOT* — Established `frontend/` as the single authoritative Source of Truth for all frontend development, eliminating dual-maintenance hazards and file sync ambiguity.
  - *Next.js Build Speed* — Clean Next.js 15 production build generating 76/76 static routes in ~9 seconds with zero errors or warnings.

- **K3s Staging Pipeline & Ordered CI Quality Gates (GOV-001):**
  - *K3s Staging Deployment Manifests* (`k8s/leadsy-staging.yaml`) — Defined isolated `leadsy-staging` namespace with ingress routing for `staging.leadsy.tech`, separate NodePorts, and independent deployment lifecycles for frontend and backend.
  - *Automated Staging Rollout* (`.github/workflows/ci.yml`) — Configured automatic builds and rollouts to `leadsy-staging` on git push to the integration branch `virtuenet`.
  - *Ordered Runner Gates* — Added `needs: test-backend` to `test-frontend` to eliminate concurrency contention on the single in-cluster GitHub self-hosted runner, preventing job acquisition timeouts.

- **WhatsApp Baileys Sidecar Hardening & Cadence Scheduler Cron (OPS-003):**
  - *Direct Readiness & Health Check Endpoint* — Added native `/health` probing route in `whatsapp-service/index.js` returning active session count, process uptime, and Baileys status.
  - *Exponential Backoff Reconnection with Jitter* — Replaced static 3-second reconnect loops with an exponential backoff formula (`delay = min(60s, 3000 * 1.5^attempt) + jitter`), safeguarding against connection spamming and rate limits during network interruptions.
  - *Automated Cadence Execution Daemon* — Hooked `leadsy:process-cadences` into Laravel console scheduler (`backend/routes/console.php`) running every 15 minutes with overlap protection and background execution.

## What's New in v1.36.0 (Lead Workspace Modularization, Tokenized OKLch Palette & Horizon Queue Governance)

- **Complete Lead Workspace Modularization (UX-004):**
  - *Transcripts Tab Extraction* (`components/leads/tabs/TranscriptsTab.tsx`) — Decoupled 540+ lines of inline transcript logic into a dedicated component supporting manual notes, audio/video upload, Lark Minutes fetch, automated BANTC qualification extraction, Lark Base synchronization telemetry, and summary PDF report downloads.
  - *Customer Journey Tab Extraction* (`components/leads/tabs/CustomerJourneyTab.tsx`) — Decoupled 200+ lines of end-to-end customer journey visualization into a modular component featuring lifecycle timelines, AI customer story generation, pre/post-meeting intelligence, and revenue journey summaries.
  - *Massive Code Reduction* — Shrunk `frontend/app/leads/[id]/page.tsx` by more than 800 lines (from ~4,400 down to ~3,600 lines), drastically accelerating client-side re-render cycles, IDE responsiveness, and team maintainability.

- **Tailwind OKLch Design Tokenization (UX-003):**
  - Replaced legacy hardcoded Tailwind utility colors (`text-blue-500`, `text-indigo-500`, `text-red-500`, `text-emerald-500`, `text-amber-500`, `bg-blue-600`) with semantic OKLch CSS variables (`text-primary`, `text-[var(--brand)]`, `text-[var(--status-danger)]`, `text-[var(--status-success)]`, `text-[var(--status-warning)]`, `text-[var(--status-info)]`).
  - Guarantees seamless dark mode adaptation, WCAG AA contrast compliance, and full adherence to `/root/AGENTS.md` Design Governance.

- **Enterprise Horizon Queue Worker Governance (OPS-002):**
  - *Dedicated Horizon Configuration* (`config/horizon.php` & `HorizonServiceProvider.php`) — Published and calibrated production queue supervisor with `auto` balancing strategy, max 5 worker processes, 256MB memory cap, 3 retry attempts, and exponential backoff (`[5, 30, 90]` seconds).
  - *Extended Worker Timeouts* — Increased default job timeout from 60s to 180s to accommodate heavy background Puppeteer/Browsershot PDF generation and multi-step AI screening workflows without premature worker termination.
  - *Role-Based Horizon Dashboard Gate* — Protected Horizon telemetry dashboard with strict role-based access (`isSuperAdmin`, `hasRole('admin')`, and configurable `HORIZON_AUTHORIZED_EMAILS`).

## What's New in v1.35.0 (Audit Plan Execution: Multi-Tenant IDOR Protection, Tab Modularization & In-Cluster Resilience)

- **Multi-Tenant IDOR Protection & Automated Integration Tests (SEC-001):**
  - *Order-to-Cash Controller Guards* (`LeadOrderToCashController`, `QuotationWorkflowController`) — Enforced strict tenant boundary checks (`authorizeQuotationAccess`, `authorizeSalesOrderAccess`) across all direct ID lookups (`show`, `update`, `destroy`, `accept`, `reject`, status transitions, conversions, and PDF generation/downloads).
  - *Automated IDOR Integration Test Suite* (`backend/tests/Feature/OrderToCashMultiTenantTest.php`) — Implemented end-to-end automated tests verifying that cross-tenant access attempts to quotations or sales orders are rejected with HTTP 403 Forbidden, while allowing lawful access for own-tenant and superadmin users.

- **Lead Detail View Modularization (UX-004):**
  - *Modular Tab Architecture* — Extracted large inline tab sections from the monolithic `frontend/app/leads/[id]/page.tsx` into decoupled, reusable components:
    - `ContactsTab.tsx` (`components/leads/tabs/ContactsTab.tsx`) with integrated Lusha enrichment and primary contact assignment.
    - `ActivitiesTab.tsx` (`components/leads/tabs/ActivitiesTab.tsx`) handling interaction timeline logging.
    - `MeetingsTab.tsx` (`components/leads/tabs/MeetingsTab.tsx`) managing legacy meeting archives and activity migration notices.
  - Zero-error TypeScript compilation verified via `npx tsc --noEmit`.

- **Cluster Operations & Build Resilience (OPS-001):**
  - *Kubernetes Liveness Probes* — Configured native `livenessProbe` health checks for `leadsy-worker` (`php artisan horizon:status`) and `leadsy-scheduler` (`pgrep -f 'schedule:work'`) in `k8s/leadsy-prod-workers.yaml`.
  - *Apt Download Retry Hardening* — Hardened `backend/Dockerfile.production` with `Acquire::Retries "3"` and `--fix-missing` to guarantee resilience against transient network timeouts during in-cluster Debian mirror downloads.

- **UI/UX Dialog Governance & Accessibility Compliance (UX-001 & UX-002):**
  - *Standardized `ConfirmDialog` Primitive* (`components/ui/confirm-dialog.tsx`) — Built an accessible, high-craftsmanship confirmation modal adhering to UI Governance standards, featuring backdrop blur, accessible focus trapping, keyboard handling (Escape to cancel), and customized tone variants (`danger`, `warning`, `default`).
  - *Zero Runtime `confirm()` & `alert()` Policy Enforcement* — Refactored all remaining native `window.confirm()` and `alert()` calls across the frontend (`/admin/ai-accounting`, `/settings/company`, `/settings/api`, `/settings/workflows`, `/settings/integrations/lark-base`, `/settings/targets/revenue`, OrderToCash quotations/orders, and PSA task/document editors).
  - *Non-Blocking Toast System Integration* — Standardized feedback notifications using `useToast` for seamless asynchronous error/success reporting without blocking the browser thread.

- **Multi-Tenancy Global Scope Expansion (ARCH-002):**
  - *Automatic Tenant Scoping on Secondary Entities* — Applied `BelongsToTenant` trait across `LeadActivity`, `LeadScore`, `LeadQualification`, and `LeadSource`.
  - Guarantees child CRM records inherit active global tenant scopes automatically during creation and querying, eliminating potential IDOR vectors on secondary entities.

## What's New in v1.33.0 (Enterprise Roadmap Sprint 2, 3 & 4: RevOps Velocity, Omnichannel Cadence, Enterprise SSO & PSrE Legal Signature)

- **Enterprise Governance & Scalability (Sprint 4):**
  - *Resource Capacity Gantt Matrix & Skill Match Recommender* — Interactive presales workload heatmap at `/professional-services/psa-dashboard` calculating weekly MD allocations, over-allocation alerts (>5.0 MD/week), bench capacity, and composite AI skill-fit scoring (60% skill fit + 40% availability).
  - *Enterprise SSO Federation (Azure AD / Okta / SAML 2.0 / OIDC)* — Multi-tenant Single Sign-On federation (`TenantSsoConfig`, `EnterpriseSsoService`, `EnterpriseSsoController`) with self-service identity provider configuration and copyable SP Entity ID / ACS URLs at `/settings/security`.
  - *PSrE Legal Digital Signature Resmi Indonesia (PrivyID / VIDA / Peruri)* — Fully compliant digital signature integration (`PrivyPsreProvider`) satisfying UU ITE 2024 & Kominfo accreditation standards with 16-digit NIK verification and e-Meterai support. Webhook listener automatically reconciles signed/rejected/expired document states.
  - *Offline-First Field Sales PWA Sync Engine* — Resilient offline client sync (`offlineSyncManager.ts`) with visual `OfflineStatusPill` in app header, persistent queue, and `FieldSalesCheckinModal` supporting GPS geotagging (`navigator.geolocation`) and photo proofs during remote factory/field sales visits.

- **Omnichannel Velocity & Autonomous AI (Sprint 3):**
  - *Multi-Touch Sales Cadence Engine* — Automated multi-channel sequences across WhatsApp, Email, Call, and Task reminders (`sales_cadences`, `sales_cadence_steps`, `lead_cadence_enrollments`, and Artisan scheduler `leadsy:process-cadences`).
  - *In-Context Sales Copilot Drawer* — Contextual AI sales copilot drawer embedded directly into Lead Detail view with quick prompts for objection handling, pricing strategies, and tailored WhatsApp openers.
  - *Unified Omnichannel Inbox (`/inbox`)* — Single-pane conversational inbox unifying incoming WhatsApp messages, enterprise email interactions, and autonomous AI SDR threads with real-time status filtering and quick lead jumps.

- **RevOps Velocity & Queue Governance (Sprint 2):**
  - *Semantic Vector & Hash Caching di Redis* — 14-day TTL semantic cache on LLM prompts and embeddings reducing external API token consumption by up to 70% and accelerating response latency under 50ms for identical presales queries.
  - *Dead-Letter Queue (DLQ) Inspector (`/admin/infrastructure`)* — Deep inspection UI for failed asynchronous jobs, stack trace visualization, single-click retry replay, and bulk queue purging.
  - *Predictive Deal Slippage Engine* — Heuristic & AI-driven pipeline velocity analysis identifying early warning indicators on stagnant high-value deals with automated mitigation playbooks.
  - *Automated SOW & BAST Document Assembler* — Dynamic document generator compiling approved PSA scopes, milestone schedules, commercial line items, and acceptance test criteria into standardized SOW and BAST legal artifacts.

## What's New in v1.32.0 (Core Reliability, UU PDP Compliance & Zero-Downtime Deployment)

- **Real-time Server-Sent Events (SSE) AI Stream** — Replaced client-side HTTP polling with an ultra-low latency SSE stream (`GET /api/leads/{id}/ai-screening/stream`) utilizing `X-Accel-Buffering: no` to eliminate reverse proxy and Cloudflare timeouts during AI screening. Includes automatic resilient polling fallback.
- **UU No. 27/2022 (UU PDP) PII Masking Gateway** — Implemented `PiiMaskingService` integrated directly into `AiOrchestrationService`. Automatically anonymizes NIK (16 digits), NPWP, bank account numbers, and payment cards before transmitting prompts to external LLMs (BytePlus, OpenAI, Gemini), and restores original tokens losslessly upon output receipt.
- **K3s Zero-Downtime Deployment Pod Hardening** — Configured Kubernetes `preStop: exec: sleep 10` hooks, `terminationGracePeriodSeconds: 45`, and strict `maxUnavailable: 0` / `maxSurge: 1` rolling updates on both frontend and backend pod manifests. Guarantees ingress routers redirect traffic smoothly without 502/504 errors during rolling releases.
- **Enterprise Architecture Audit & 4-Sprint Strategic Roadmap** — Added official enterprise audit documentation (`audit/2026-10-27_ENTERPRISE_AUDIT_REPORT.md`) and 4-sprint execution plan (`docs/strategy/enterprise-execution-roadmap-sprint-1-to-4.md`).

## What's New in v1.31.0 (Map & Territory Discovery UI/UX Craftsmanship & Intentional Pinning)

- **Intentional Territory Pinning Mode** — Replaced accidental map click shifts with a deliberate "Set Center on Map" targeting mode. Moving the search center now requires active engagement, preventing incidental clicks from resetting sales territories.
- **Collapsible Flexible Workspace Panels** — Added minimize/expand toggles for both the left search filters and right results panel, enabling sales reps to effortlessly switch between compact inspector view and full-screen geospatial territory exploration.
- **Unified Clean Search Sidebar** — Eliminated nested card clutter in favor of an ergonomic, cohesive search workflow with sticky "Run Discovery Scan" action, integrated GPS targeting, and compact preset selectors.
- **Interactive Fly-To Map Navigation** — Added one-click "Locate on Map" targeting on all result cards that smoothly animates camera focus and zooms directly to the business coordinate.
- **Direct WhatsApp Communication & Quick Pipeline Ingestion** — Added direct chat links and instant 1-click addition to the pipeline directly from list cards.
- **Leadsy Design System Governance Alignment** — Cleaned up rogue bouncing animations and hardcoded hex colors, standardizing radius circle overlays and territory target pins with theme variables (`--brand`).
- **AI Sync Pipeline Error Safeguard** — Fixed object casting error preventing `[object Object]` from masking underlying gateway/network feedback.

## What's New in v1.30.0 (SaaS Platform Admin Phase 1 & 2: Dynamic Plan Packaging & Tenant 360 Console)

- **Dynamic Plan & Packaging Engine (Phase 1)** — Implemented database-driven product tiers (`plans` table and `Plan` model) replacing static mock arrays. Supports configurable seat limits, extra seat unit pricing, lead database quotas, disk storage limits (GB), monthly AI budget caps (USD), and WhatsApp channels.
- **Live MRR / ARR Financial Recalculation** — Added dynamic platform telemetry aggregating active tenant subscriptions, annual billing discounts, and live Monthly Recurring Revenue / Annual Recurring Revenue.
- **Plan Packaging Safeguards** — Built deletion protection preventing removal of product plans currently linked to active tenant organizations.
- **Dedicated Tenant 360° Management Console (Phase 2)** — Created `/admin/tenants/[id]` with 7 dedicated operational inspection tabs:
  1. *Overview & Resource Quotas:* Real-time gauges for Seats, Leads, Disk, and AI Budget Cap with token usage telemetry and corporate legal metadata.
  2. *Users & Team Roster:* Direct user roster with one-click secure temporary password generation modal and suspension toggles.
  3. *Subscriptions & Lifecycle:* Plan reassignment, monthly/annual cycles, and 1-click trial extensions (+7, +14, +30 days).
  4. *Modules & Entitlements:* Granular feature flags with inheritance resolution between plan defaults and tenant custom overrides.
  5. *Integrations Health:* Lark Bitable 2-way sync status and WhatsApp multi-device gateway connectivity.
  6. *Activity Audit Trail:* Tamper-evident workspace-specific audit logs.
  7. *Danger Zone:* Organization read-only lock/suspension, immutable full JSON data dump export, and Redis cache flushes.
- **Tenant Directory Navigation** — Added quick 360° Console launch links across all organization records in the Tenants Directory.
- **Map & Territory Discovery High-Velocity UX Overhaul** — Implemented visual interactive radius circle overlay (`<Circle>`), click-to-pinpoint territory center on map canvas, GPS current location auto-detection, quick radius preset pills (`[1 km]`, `[3 km]`, `[5 km]`, `[10 km]`, `[25 km]`), saved territory presets management, bulk selection & 1-click batch lead import to pipeline, instant contact availability indicators (Phone/Web badges), and direct WhatsApp communication links.

## What's New in v1.29.0 (Presales & Solution Architecture Foundation — Increment 1 Discovery Workspace)

- **Presales Discovery & Qualification Workspace** — Implemented structured discovery architecture (`lead_discovery_records` schema and `LeadDiscoveryRecord` model) linked 1:1 to `Lead`. Centralizes business context, technical/systems architecture, governance personas, and technical constraints.
- **Deterministic Discovery Completeness & Readiness Engine** — Built `DiscoveryCompletenessService` evaluating qualification completeness (0–100%) and solution design readiness based on filled mandatory sections and verified requirements.
- **Field-Level Provenance & Fact/Assumption Separation** — Introduced strict provenance categorization (`confirmed`, `assumption`, `ai_suggested`) to prevent unverified machine drafts from masquerading as confirmed client requirements.
- **Unified BANT Qualification Snapshot** — Seamlessly integrated BANT qualification (`budget`, `authority`, `needs`, `timeline`, and provenance) from the single source of truth in `leads` without redundant data entry.
- **Discovery Workspace UI Tab** — Mounted `DiscoveryWorkspaceTab` under the *AI Intelligence* tab group in the Lead Detail view with category filters, real-time completeness progress, and provenance breakdown.
- **APIs & Automated Feature Tests** — Added `GET /api/leads/{id}/discovery`, `PUT /api/leads/{id}/discovery`, and `POST /api/leads/{id}/discovery/validate` with automated feature test coverage (`LeadDiscoveryTest`).

## What's New in v1.28.0 (Sprint 5 AI Polish & Source Quality — 100% AI Roadmap Completion)

- **G3.7 Executive Account Review Generator (QBR / Monthly Review)** — Created `AccountReviewGeneratorService` hooked into `AiOrchestrationService` (`feature: ai_account_review_generator`). Synthesizes account health metrics, milestone completions, satisfaction feedback, and forward expansion roadmaps into executive-ready business reviews. Exposed `POST /api/leads/{lead}/account-review/generate`.
- **G3.8 Context-Aware Customer Success Playbook AI** — Built `CustomerSuccessPlaybookService` hooked into `AiOrchestrationService` (`feature: cs_playbook_ai`). Generates step-by-step tactical guidance for CSMs facing account risk scenarios (churn recovery, onboarding unblocking, executive departure, unresolved complaints, or expansion pitches), including tailored Indonesian B2B outreach drafts. Exposed `POST /api/leads/{lead}/cs-playbook/generate`.
- **G1.2 Lead Source Quality Analytics Engine** — Implemented `LeadSourceQualityService` to continuously evaluate, score, and rank acquisition channels (Google Maps Discovery, WhatsApp, IDX, CSV Import, Manual) based on average lead score, qualification conversion rate, and win rate with strategic scaling recommendations. Exposed `GET /api/analytics/lead-source-quality`.
- **100% AI Roadmap Lifecycle Coverage** — Marked all 14 AI roadmap functions across Phase 1, Phase 2, and Phase 3 as complete in `ai_functions_audit.md`.

## What's New in v1.27.0 (Sprint 4 AI Customer Success Advanced — Renewal Intel, NPS/CSAT Tracking & CSM Alerts)

- **G3.4 Contract Renewal & Upsell/Cross-Sell Intelligence** — Created `CustomerRenewalIntelligenceService`, `customer_renewal_opportunities` schema, and `CustomerRenewalOpportunity` model. Continuously scans active client sales orders for renewal windows (flagging critical <= 30 days and high <= 60 days) and identifies whitespace cross-sell opportunities from the Leadsy product catalog with talking points. Exposed `GET /api/customer-success/renewals` and `GET /api/leads/{lead}/renewal-intelligence`.
- **G3.5 NPS/CSAT Tracking & Sentiment Monitoring** — Built `CustomerFeedbackService`, `customer_feedbacks` schema, and `CustomerFeedback` model. Automatically categorizes NPS (0–10) and CSAT (1–5) survey responses, evaluates sentiment, and flags dissatisfied detractor responses with automated critical alerts. Exposed `POST /api/leads/{lead}/feedbacks` and `GET /api/leads/{lead}/feedbacks`.
- **G3.6 Proactive CSM Alert System** — Created `CsmProactiveAlertService` and Artisan console command `leadsy:detect-csm-alerts` scheduled daily at 09:00 in `routes/console.php`. Dispatches actionable `AiAttentionHighlight` alerts for renewal proximity, detractor customer feedback, and health drops. Exposed `GET /api/customer-success/proactive-alerts`.

## What's New in v1.26.0 (Sprint 3 AI Customer Success Foundation — Health Scoring, Onboarding Workflow & Churn Detection)

- **G3.1 Multi-Factor Customer Health Score Engine** — Introduced `CustomerHealthScoreService`, `customer_health_scores` schema, and `CustomerHealthScore` model. Evaluates active/won clients across 4 weighted dimensions: Activity Recency & Frequency (30%), Onboarding Milestone Execution (25%), AI Evaluation Sentiment & Objections (25%), and Relationship Stability (20%). Categorizes accounts into `thriving`, `healthy`, `at_risk`, and `critical` with automated trend analysis. Exposed endpoints `GET /api/customer-success/health-scores`, `GET /api/leads/{lead}/health-score`, and `POST /api/leads/{lead}/health-score/recalculate`.
- **G3.3 Post-Won Automated Onboarding Workflow** — Built `CustomerOnboardingWorkflowService`, `customer_onboarding_milestones` schema, and `CustomerOnboardingMilestone` model. Automatically provisions tailored onboarding milestones (Kickoff, Technical Setup, Training, Go-Live Verification, QBR) with deliverables and timelines upon deal closing. Exposed `GET /api/leads/{lead}/onboarding-milestones`, `POST /api/leads/{lead}/onboarding/generate`, and `PUT /api/onboarding-milestones/{milestone}`.
- **G3.2 Proactive Churn Risk Detection & Early Warning Alert** — Created `ChurnRiskDetectionService` and Artisan command `leadsy:detect-churn-risks` scheduled daily at 08:30 in `routes/console.php`. Proactively flags clients suffering from communication lulls (>14/30 days), delayed onboarding, or health drops, creating `AiAttentionHighlight` alerts with specific CSM intervention tactics. Exposed `GET /api/customer-success/churn-risks`.
- **Updated Lifecycle Coverage Visualization** — Fully refreshed the Mermaid lifecycle coverage architecture diagram in `ai_functions_audit.md` reflecting completed gaps across Phases 1, 2, and 3.

## What's New in v1.25.0 (Sprint 2 AI Engagement Hardening — Stalled Deals, Funnel Stage Recommendation & Battle Cards)

- **G2.2 Stalled Deal Detection & Automated Alerts** — Implemented `StalledDealDetectionService` to proactively monitor deals across all open pipeline stages that exceed inactivity thresholds (default 14 days, customized to 7 days for proposal/negotiation stages). Generates `AiAttentionHighlight` records with high/critical severity and structured recovery playbooks (executive alignment, ROI proofs, multi-channel check-ins).
- **Automated Inactivity Scan Command** — Added the Artisan command `leadsy:detect-stalled-deals` scheduled daily at 08:00 in `routes/console.php` with custom threshold day support (`--days=`). Exposed `GET /api/deals/stalled` and `POST /api/deals/stalled/check`.
- **G2.4 AI-Powered Funnel Stage Recommendation** — Created `FunnelStageRecommendationService` evaluating lead score, BANT-C validation completeness, AI evaluation sentiment, and stage sequence prerequisites to guide sales teams on when to advance, hold, or close deals. Exposed endpoints `GET /api/leads/{lead}/stage-recommendation` and `POST /api/leads/{lead}/apply-stage-recommendation` (recording stage audit trails in `lead_funnel_history`).
- **G2.3 AI Competitive Battle Card Generation** — Added `lead_battle_cards` schema, `LeadBattleCard` model, and `CompetitiveBattleCardService` hooked into `AiOrchestrationService` (`feature: competitive_battle_card`). Automatically generates competitive strengths, vulnerabilities, tactical objection counters, talking tracks, and pricing intelligence when competitors are identified. Exposed `GET /api/leads/{lead}/battle-cards` and `POST /api/leads/{lead}/battle-cards/generate`.

## What's New in v1.24.0 (Sprint 1 AI Lifecycle Quick Wins — Automated Enrichment & Interaction Re-Scoring)

- **G1.1 Automated Lead Creation Enrichment** — Integrated `LeadEnrichmentTriggerService` into `MapDiscoveryController::addToLeads` and `WhatsAppController::convertToLead`. Leads sourced from Google Maps place discovery or WhatsApp conversations are now automatically enriched with Google Maps metadata, contact discovery, deterministic scoring, and ICP profiling upon creation.
- **G2.1 Automated Interaction Re-Score & Intelligence Engine** — Created `LeadInteractionRescoreService` to orchestrate deterministic lead re-scoring (`ScoreLeadJob`), qualification assessment (`QualifyLeadJob`), ICP match evaluation (`ICPMatchLeadJob`), and revenue intelligence recalculation (`RunLeadIntelligenceJob`).
- **Activity & Transcript Lifecycle Hooks** — Automatically trigger the interaction re-score engine whenever a sales activity is logged (`LeadActivityService`), manual activity is created, meeting transcripts are analyzed via AI (`AnalyzeTranscriptJob`), or transcript BANTC extractions are saved (`SaveTranscriptAnalysisJob`).
- **Cross-Database Deduplication Compatibility** — Enhanced phone deduplication in `DeduplicationService` to support in-memory/SQLite testing seamlessly alongside PostgreSQL/MySQL production regex functions.

## What's New in v1.23.0 (BytePlus ModelArk & One-Click AI Pre-Meeting Screening)

- **One-Click Superadmin AI Pre-Meeting Screening & Qualification Engine** — Added a 5-stage sequential AI screening pipeline (`PreMeetingAiScreeningOrchestratorService`) to evaluate whether leads are genuinely eligible for sales meetings before scheduling. Features include single-lead execution, selected-lead batch processing, global "Screen All Unassessed Leads" background queue dispatch, and strict superadmin role-gating.
- **BytePlus ModelArk AI Provider** — Added native support for BytePlus ModelArk (`https://docs.byteplus.com/en/docs/ModelArk/1330310`) with full OpenAI-compatible protocol orchestration.
- **Model Catalog & Dedicated Endpoints** — Pre-populated popular BytePlus LLMs (Doubao 1.5 Pro/Lite/Vision, DeepSeek R1/V3, Skylark 2 Pro, GLM 4, Qwen 2.5 72B, Moonshot v1) with support for custom BytePlus Model Endpoint IDs (`ep-*`).
- **Flexible Region & Coding Plan Endpoints** — Integrated support for Standard API endpoints (`https://ark.ap-southeast.bytepluses.com/api/v3` or `https://ark.eu-west.bytepluses.com/api/v3`) and ModelArk Coding Plan (`https://ark.ap-southeast.bytepluses.com/api/coding/v3`).
- **AI Defaults UI Enhancements** — Enhanced Settings → AI Defaults with provider auto-filling, endpoint tips, connection health checks, and global feature routing support.

## What's New in v1.22.0 (Lark Meeting Transcript Import)

- **Lark Meeting Transcript URL Import** — Implemented the ability to import a Lark Meeting Transcript directly by pasting a Lark Meeting or Minutes URL. The system validates the URL, resolves the recording and minute tokens, imports the raw transcript via the Lark API, and automatically queues the existing AI analysis pipeline. Includes robust duplicate detection and background progress polling in the UI.

## What's New in v1.21.0 (Professional Services PSA Lite)

- **PSA Lite Execution Tracking** — Implemented execution tracking for approved plans.
- **Work Logs** — Logging timesheets with backend validation against active plans, recalculating Actual ManDays and Costs.
- **Actual vs Estimated Variance** — Dynamically tracks burn rate, variance percentage, and overrun status based on global PSA Settings.
- **Change Requests** — Scaffolded tracking for project changes impacting timeline or commercial costs.
- **Project Acceptance (BAST)** — Document generation logic, validating required checklist completion (e.g., UAT, Handover) before allowing BAST generation.
- **PSA Dashboard & UI** — Added the PSA Lite Dashboard for overview health of active projects, and nested execution tabs within the Project Plan Details page (Summary, Work Logs, Change Requests, BAST).

## What's New in v1.14.2 (AI Orchestration Fixes)

- **AI Prompt Compilation Fix** — Resolved a `TypeError` in `AiOrchestrationService` caused by array-based system/user prompt outputs being checked as strings. The orchestrator now properly merges and executes multi-part prompts.
- **Queue Worker Defaults** — Updated the local `npm run dev` script to properly listen to custom queues (`enrichment`, `intelligence`, `scoring`) alongside `default`, ensuring automated jobs execute correctly.

## What's New in v1.14.1 (Brand Field & Lark Sync Updates)

- **Brand Identifier** — Added a dedicated `Brand` field to the Leads model. The brand is now editable, visible on lead lists and details, and supports CSV imports.
- **Always-on Lark Sync** — Modified the `LeadObserver` so that *any* update to a lead's record now automatically pushes updates to the integrated Lark Base (provided `company_name` is present and sync rules allow).

## What's New in v1.14.0 (AI Enrichment Automation)

- **Automated Lead Enrichment Pipeline** — Migrated from hardcoded data mapping to a strict JSON AI Orchestration pipeline (`LeadEnrichmentAiOrchestrator`). Leads are now automatically standardized, categorized, and scored via AI on creation.
- **AI Defaults Configuration** — Upgraded the Settings > AI Defaults panel to support complex AI configurations, including `System Prompt`, `User Prompt`, `Output Contract` (JSON Schema), and `Variables Schema` for strict orchestration.
- **Unified Location Discovery** — Fully integrated Google Maps text-search fallback during enrichment to maximize valid coordinates even when location data is minimal.

## What's New in v1.13.0 (IDX Public Companies Integration)

- **IDX Leads Generator** — Added a new sub-module under Leads Generator to search and import companies from Bursa Efek Indonesia (IDX).
- **Auto Data Mapping** — Automatically maps IDX Sektor and Industri into Leadsy Industry, SubIndustry, and Business Category structures. Leads imported from this module are tagged with Lead Source "IDX".

## What's New in v1.12.0 (Split Target & KPI)

- **Revenue and KPI Target Separation** — Refactored the unified Targets module into two distinct systems: `Revenue Targets` for monetary goals and cascading, and `KPI Targets` for non-monetary operational goals (e.g., meeting quantity, conversion rates).
- **Backend Schema Refactor** — Replaced `targets` and `target_cascade_allocations` tables with `revenue_targets` and `kpi_targets`. Reimplemented `RevenueTargetController` and `KpiTargetController` APIs.
- **Frontend Settings Split** — Updated the Settings navigation and created dedicated pages for `Target Revenue` and `Target KPI`. 
- **Dashboard Synchronization** — Updated the `DashboardController` so actual achievement percentages map to the correct new target schemas based on user roles.

## What's New in v1.11.0 (Advanced Lark Base Sync & Meeting Summary)

- **Advanced Lark Base Sync** — Upgraded the existing Lark Base integration to support robust record-level two-way synchronization. Users can now explicitly map Leadsy fields to Lark Base fields. The system automatically triggers syncing via queued jobs whenever a lead is updated. Added a manual "Sync to Lark Base" action on the Lead Detail page.
- **Meeting Summary PDF Automation** — AI transcript evaluations can now be converted to enterprise-grade Meeting Summary PDFs. Generating the PDF automatically uploads/attaches it to the mapped Lark Base attachment field using backend queues. Added manual generation and download buttons within the Transcripts tab.

## What's New in v1.10.0 (Target & Cascade V2)

- **Role-Based Target System** — Decoupled the target system from the rigid sales-revenue-only model. Users can now be assigned different target types (amount, percentage, quantity, score, days) based on their role (Sales, Presales, CSM, Account Manager).
- **Cascade Allocation Refinement** — Cascade allocation is now strictly reserved for Sales revenue targets. Other roles define independent goals without forced cascading down the hierarchy.
- **Team Performance Dashboard Update** — Integrated the new `targets` architecture into the Team Performance Dashboard, evaluating real-time actual achievements directly against the role-specific targets configured in the system.

## What's New in v1.9.4 (Confidentiality Engine)

- **10-Block Confidentiality Dashboard** — A robust, matrix-based dashboard identifying, explaining, and tracking data sensitivity and access exposure.
- **Rule-Based Scoring Engine** — Backend engine deriving sensitivity dynamically from deal stage, BANTC, transcripts, and financial value (ADR-028).
- **Explainable UI Drawers** — The dashboard provides transparent "Why This Score?" JSON-based drilldowns without polluting core data tables.

## What's New in v1.9.3

- **Database-Driven Team Performance Dashboard** — Rebuilt the Team Performance dashboard to completely drop all mocked data. The dashboard now strictly calculates real-time metrics across 10 structured blocks (Overview KPIs, Role Matrix, Risk Center, Lifecycle Funnel, Target vs Achievement, Revenue Contribution, Leaderboard, Historical Trends, Bottlenecks, and Manager Hierarchy) using native database queries via the unified `RoleKpiCalculationService`.

## What's New in v1.9.2

- **Lead Role Assignment & Order-to-Cash Module** — Upgraded the lead system to support assigning multiple commercial roles (Sales, Presales, CSM) per lead with defined contribution percentages. Added full Order-to-Cash lifecycle tracking, including Quotations and Sales Orders for revenue realization.
- **Team Performance Dashboard Update** — Adjusted the Team Performance Dashboard to accurately reflect role-based contribution percentages for revenue metrics, mapping to the new `lead_sales_orders` and `lead_role_assignments` tables.
- **Product Details UI Revamp & Bug Fixes** — Revamped the UI layout for Product SaaS Pricing tiers into a clean grid system. Fixed an async state bug that caused the Product Specification Comparison modal to render as blank, and improved UI component robustness.

## What's New in v1.9.1

- **Team Performance Dashboard UI Revamp & Drilldown** — Replaced individual user cards on the Team Performance tab with aggregated team-level KPI blocks (Sales, Presales, Account Manager, CSM) including dynamic widgets like progress donuts and key metrics. Clicking on any block now drills down directly into a filtered lead modal.
- **Product Details UI Revamp** — Completely overhauled the Product Management interface. Migrated from a single accordion layout to dedicated product detail pages (`/products/[id]`) with a structured 5-tab design: Overview, Targeting & Match AI, Product Tiers, Question Guide, and Comparison & Scraping. Added a dedicated `website_url` field to directly power automated feature scraping and specifications comparison over time.

## What's New in v1.9.0

- **AI Output Governance Layer** — Introduced a strict governance system for all AI-generated outputs (morph-mapped). Outputs can now be versioned, manually edited (with JSON validation), and explicitly approved to freeze their state.
- **Dashboard Confidentiality Matrix** — Replaced the generic KPI layout with an exposure-based confidentiality matrix panel displaying aggregate AI findings and active RBAC visibility limits.
- **Product Specification Scraping & Comparison** — Added an integrated UI to scrape product website updates, detect discrepancies between live specs and CRM data using AI, and submit `update_suggestions` for human approval instead of overwriting records silently.
- **AI Attention Highlights** — Added global tracking and widgets for entity-specific risk, data gap, and opportunity highlights extracted automatically from JSON payloads.
- **Database Snapshots Update** — Refreshed the PostgreSQL database snapshots to include new AI governance tables (`ai_generated_outputs`, `ai_output_versions`, `ai_attention_highlights`, `product_scrape_runs`, `product_specification_comparisons`, `product_update_suggestions`).

## What's New in v1.8.0

- **Batch Delete Leads** — Implemented bulk deletion for leads, restricted strictly to `super_admin` users, available from the Leads index page.
- **Lark Meeting Transcripts AI Analysis** — Added the ability to fetch meeting transcripts natively from Lark Minutes via a simple URL link. The AI automatically analyzes the transcript to extract intent, objections, and buying signals, integrating seamlessly into the existing Transcripts tab in Lead details.

## What's New in v1.7.4

- **Usage & Health Dashboard** — Improved UI rendering of ApexCharts in dark theme by overriding CSS variables with explicit hex colors. Added a new timeline Slicer (Today, Last 7 Days, Last 30 Days, Last 90 Days, This Year) mapped directly to API analytics filters.
- **Lark Base Integrations** — Expanded Lark Base capability to support multiple Bases and Tables per tenant. Moved Lark Base setup to a dedicated page (`Settings -> Integrations -> Lark Base`). Added URL token extraction to seamlessly support pasting full Lark Base URLs instead of only the raw token. Fixed API mismatches and improved error handling for 91402 (NOTEXIST) exceptions.
- **Database Snapshots Update** — Refreshed the PostgreSQL database snapshots (`leadsy_full_structure_and_data_2026_06_24.sql`) to include the new `lark_base_id` and `lark_table_id` schema on the `leads` table as well as the new `meeting_link` column.

## What's New in v1.7.3

- **Pre-Meeting Brief Endpoint Fix** — Fixed a `404 Route Not Found` error when generating Pre-Meeting Briefs by aligning the backend API route (`/generate`) with the frontend mutation call.

## What's New in v1.7.2

- **AI Formatting & PHP Timeouts Fix** — Fixed timeout errors on heavy AI calls (Pre-Meeting Brief & Customer Journey) by increasing max execution time. Also correctly passed the tenant's base currency to AI so it does not hallucinate "USD" on Customer Journey stories.
- **Sync Currency Permission Bug** — Fixed an implicit authorization block (`$this->authorize()`) that was throwing 403 errors when syncing the IDR exchange rate, even for users who possessed the `integrations.manage` role.

## What's New in v1.7.1

- **Customer Journey & Pre-Meeting Brief Fix** — Fixed a 403 Unauthorized error that was preventing the Pre-Meeting Brief and Customer Journey data from loading and displaying in the UI. Replaced implicit policy checks with explicit direct `visibleTo` checks.
- **Node.js Deprecation Fix** — Updated Github Actions `actions/checkout` to v4 and `shivammathur/setup-php` to v2 to resolve Node.js 20 deprecation warnings in CI/CD pipelines.

## What's New in v1.7.0

- **AI Feature Bug Fixes** — Fixed the "Generate Brief" and "Customer Journey" buttons that were failing due to incorrect AI response parsing logic on the backend.
- **IDR Exchange Rate Feature** — Added a new database-backed feature to fetch and store Exchange Rates for all currencies dynamically based on the active base currency (e.g. USD or IDR) using the Open ExchangeRate-API. Included a manual sync button in the Settings > Currency page.
- **Database Snapshots Update** — Refreshed the PostgreSQL database snapshots (`backup_leadsy_2026-06-20_v1.7.0.sql`) to include the new `exchange_rate`, `base_currency` and `exchange_rate_updated_at` columns on the `currencies` table.

## What's New in v1.6.4

## What's New in v1.6.3

- **UI & CI Fixes** — Restored missing `progressive-flux-loader` UI component to resolve CI/CD pipeline build errors.
- **Lead Detail Tabs Fix** — Fixed data binding and tab conditions for "Pre-Meeting Brief" and "Customer Journey" to render correctly instead of showing empty screens.
- **Integration Setting Layout Alignment** — Removed fixed-width constraints on the Integration Setting page so it scales dynamically to match other settings pages.

## What's New in v1.6.2

- **Team Performance Dashboard Improvement** — Revamped the dashboard visual layout by adding dynamic group-filtered summary cards, a top performers leaderboard ranking, interactive individual target progress trackers, and modern hover interactions for roles (Sales, Presales, Account Manager, CSM).

## What's New in v1.6.1

- **Database Snapshots Update** — Refreshed the PostgreSQL full structure+data and deploy snapshots (`leadsy_full_structure_and_data_2026_06_12.sql` and `leadsy_deploy_data_2026_06_12.sql`) and added a new forced re-import migration `2026_06_12_000001_force_reimport_snapshot_june12.php` to clean-apply the fresh data on the VPS during deployment.

## What's New in v1.6.0

- **Local WhatsApp Workspace Isolation** — Isolated contacts, messages, and active sockets per logged-in user to guarantee user data privacy.
- **Active WhatsApp Users Monitor** — Added an administration monitor dashboard under Settings -> Integrations displaying currently connected user sessions with a force disconnect action.
- **Mekari Qontak Auth Simplification** — Added support for simple Bearer token authentication in the Mekari Qontak service, falling back to HMAC signature verification if bearer parameters are missing.
- **Conversation-to-Lead Conversion** — Implemented a "Convert to Lead" button and stage/funnel selection modal next to "Analyze" on both Local WhatsApp and Qontak conversations.
- **User Deletion with Resource Transfer** — Implemented safe user deletion requiring the transfer of owned active leads and direct report relationships to another selected recipient user before permanent deactivation.

## What's New in v1.5.4

- **Local User Database & Structure Sync to VPS** — Refreshed the local database records and schema snapshots (`leadsy_full_structure_and_data_2026_05_30.sql` and `leadsy_deploy_data_2026_05_30.sql`) and added a new forced re-import migration `2026_06_04_000001_force_reimport_user_snapshot.php` to clean-apply the fresh data on the VPS during deployment.

## What's New in v1.5.3

- **Targeted Container Detection on VPS** — Enhanced `sync-db-local-to-vps.sh` and `db-restore-prod.sh` to prioritize the exact running PostgreSQL container UUID (`postgres-aps4zkidae9b54ogoz8uc6z4`) before falling back to generic name matching.
- **Forced Database Snapshot Sync** — Created a dedicated Laravel migration `2026_06_03_000001_force_reimport_leadsy_snapshot.php` to clean and re-import the database snapshot during VPS redeployment, ensuring all missing settings and records (Industries, Lead Channels, Users, Roles, Targets, and Leads) are successfully synchronized.

## What's New in v1.5.2

- **Database Triggers & Synchronization Fix** — Added `--disable-triggers` to the data-only pg_dump command, enabling the Laravel migration importer to match and truncate target tables on the production VPS before inserting fresh snapshots. This resolves sync discrepancies for Industries, Lead Channels, Users, Roles, Targets, and Leads.

## What's New in v1.5.1

- **Settings Navigation & Layout Reorganization** — Simplified the platform settings by clustering the 16 flat settings sub-menus into 5 logical categories (User & Targets, CRM Taxonomy, AI Intelligence, Integrations, System & Security) across the sidebar navigation and dashboard landing page.
- **Database Snapshots Update** — Refreshed the PostgreSQL full and deploy snapshots (`leadsy_full_structure_and_data_2026_05_30.sql` and `leadsy_deploy_data_2026_05_30.sql`) to keep production data records aligned with local development.

## What's New in v1.5.0

- Upgraded all dashboard widgets (funnels, volumes, markets, lead origins, pipeline quality, and revenue achievement) to use interactive, animated, client-side charts powered by ApexCharts and Highcharts.
- Added support for dark/light mode automatic theme synchronization across all chart layouts.
- Integrated a new AI Executive Insights panel at the top of the dashboard summarizing pipeline explanation, critical risk points, and strategic decisions for C-level executives.
- Configured prompt templates and provider model routing for the AI Insights feature in Settings -> AI Defaults.
- Refreshed PostgreSQL structure+data and deploy snapshots.

## What's New in v1.4.0

- Added a "Subsidiary of" (parent company) relationship to leads, allowing grouping and managing organizational hierarchies.
- Implemented Google Maps Preview embed card on the Lead Detail page for easier onsite meeting planning.
- Unified the Lead Edit Form so that editing lead details and company information uses the same complete modal with all fields, both in the overview summary and the detail view.
- Refreshed database migrations/snapshots so that fresh deployments carry the correct structure, passwords, and records.

## What's New in v1.3.0

- Migrated the complete development stack to run natively on macOS host using Homebrew services (PostgreSQL, Redis, native PHP, Node.js) instead of Docker Desktop.
- Configured Laravel backend, Next.js frontend, and WhatsApp sidecar services to run natively on local ports 3001, 3000, and 3002.
- Added a `LinkedIn URL / Username` input field to manual Add and Edit contact forms in the lead details view.
- Implemented automated backend validation and normalization for the manual LinkedIn field (normalizes usernames/handles to full URLs).
- Refreshed database migrations/snapshots so that fresh deployments carry the correct structure, passwords, and records.

## What's New in v1.2.9

- Aligned the Contact Search features to follow the OpenSearch 1.1 Draft 6 specification.
- Added a public OpenSearch Description Document (OSDD) XML descriptor file at `frontend/public/opensearch.xml`.
- Registered and implemented `GET /api/opensearch/contacts` on the Laravel backend to support queries via URL templates (substitutes `{searchTerms}`, `{count}`, and `{startIndex}`).
- Supported search outputs in OpenSearch-compliant RSS 2.0 (with XML namespaces), Atom 1.0, and JSON formats based on format parameters or Accept headers.
- Introduced Google Service Account credentials support (`GOOGLE_SEARCH_SERVICE_ACCOUNT_EMAIL`, `GOOGLE_SEARCH_SERVICE_ACCOUNT_PRIVATE_KEY`, `GOOGLE_SEARCH_SERVICE_ACCOUNT_PROJECT_ID`) for Custom Search configurations.

## What's New in v1.2.8

- Lead Detail Contacts now supports Add Contact → Search by AI for LinkedIn PIC discovery from the lead company name.
- Settings → AI Default now includes the `lead_contact_ai_search` feature route for choosing the AI provider/model behind contact search.
- AI Search candidates stay as previews until the user clicks Add to Contact, then they become lead contact records with LinkedIn URL/ID context.
- Lusha is now exposed from each LinkedIn-backed contact, so hidden email/phone enrichment runs after a contact exists instead of replacing Add Contact.

## What's New in v1.2.7

- Lark Base Push to Lark now reads field metadata and coerces Leadsy values to the target Lark field type before writing, reducing `TextFieldConvFail` and similar conversion errors.
- Added the Leadsy → Lark Base field type guide in `docs/strategy/lark-base-field-type-guide.md`.
- Lark Base Push/Pull now opens a progress popup and finishes with per-sync Add, Update, Delete, Failed, Attempted, and per-record result details.
- Failed Lark Base sync rows now show the provider/application reason so users can see whether the issue is credential, record, mapping, or API related.
- Lark Base Push to Lark now includes legacy/global Lead records with empty `tenant_id`, so existing generated/imported leads can be synced from saved Base mappings.
- Lark Base manual sync now reports attempted, synced, skipped, and failed records, with the first provider error surfaced in Integration Setting.
- Lark Base saved mapping controls now disable impossible push/pull actions based on the selected sync direction.
- Long-term CRM expansion is on hold while active development focuses on Lead Generator and Lead Intelligence.
- Active focus plan: `docs/strategy/lead-generator-intelligence-focus.md`.
- Integration Module Phase 1 adds isolated integration tables plus AES-256-GCM credential storage for future inbound lead channels.
- Frontend navigation now groups Map & Territory under Leads Generator, with a Social & Platform Generator submenu and credential setup in Settings → Integration Setting.
- Integration Setting now uses a researched platform-specific credential matrix and active connection checks/previews where official lightweight API validation is available.
- Google Ads Integration Setting now shows a mode dropdown and only displays fields related to Google Ads API OAuth or Lead Form Webhook mode.
- Google Ads Integration Setting now supports OAuth URL generation and refresh-token based API connection testing against accessible customers.
- Lusha enrichment now uses a two-step V3 journey: preview PIC candidates first, then reveal phone and save to the current lead only after user confirmation.
- Lusha reveal is gated until the lead's initial score reaches 60, reducing paid enrichment on low-fit leads.
- Integration credentials now use authenticated encryption envelopes with scoped AAD and HMAC-SHA256 blind fingerprints for duplicate detection without plaintext exposure.
- Integration foundation tests cover encryption/decryption, AAD rejection, tenant-linked connections, credential stores, entity mappings, webhook idempotency keys, and provider auth failure state changes.
- Recent completed slice from the paused v1.2 track: Lead Pool ownership controls with unassigned filter, claim, and assign/reassign owner actions.

## What's New in v1.1.0

- Mobile Field Sales MVP under `mobile/` for Android/iOS with Lead Inbox, Lead Detail, one-tap sales actions, Sales Visit, GPS Clock In/Out, photo evidence, client signature, visit result, and notes.
- Sales Visit backend tables and APIs for visit audit trails, GPS distance checks, evidence media, and fake-location risk signals.
- Expo Go testing helper: run `npm run mobile:expo-go`, scan the QR, and test on a phone on the same Wi-Fi.
- Lark SSO Custom App login flow with backend callback, Sanctum token persistence, and role preservation.
- Lark Base two-way sync with table preview, manual Leadsy Leads ↔ Lark Base field mapping, Auto Match assistance, and manual push/pull controls.
- Deploy database snapshots refreshed so fresh environments can import current schema and data.
- Dashboard sales metrics documented: Achievement Sales uses realized Closed Won deal value, while funnel Won remains a pipeline/terminal estimate unless explicitly changed.

## Repository layout

| Path | Purpose |
|------|---------|
| `BRD` | Single source of truth for requirements |
| `docs/` | Phase plans, ADRs (`decisions.md`), progress, risks |
| `frontend/` | Active Next.js UI source of truth (App Router, Tailwind, React Query, Zustand) |
| `mobile/` | Expo/React Native field-sales app for Android and iOS |
| `backend/` | Laravel API (bootstrap when PHP/Composer or Docker available) |
| `app/`, `components/`, `lib/`, `store/` | Deprecated root UI mirror kept only as a compatibility layer |

## Frontend source of truth

The running UI is `frontend/`.

- `docker-compose.yml` builds the frontend service from `./frontend`
- local UI commands should be run in `frontend/`
- new pages, components, stores, and helpers should be created in `frontend/`
- the root Next.js tree is deprecated and should not receive new feature work

## Prerequisites

- Node.js 20+ (for `frontend/`)
- PHP 8.3+, Composer, extensions Laravel needs **or** Docker with Composer image
- Docker (optional): PostgreSQL 16 and Redis via `docker compose up -d`

## Quick start — frontend

```bash
npm run dev
```

The root `npm run dev` command is now a compatibility wrapper that delegates to `frontend/`.

Direct usage is still preferred:

```bash
cd frontend
npm install
npm run dev
```

Open [http://localhost:3000](http://localhost:3000).

## Feature Usage Notes

- Mobile field sales app: `mobile/` provides the Android/iOS companion for sales users, focused on lead inbox, lead detail, one-tap call/WhatsApp/email/Maps actions, sales visit clock-in/out, photo evidence, client signature, GPS capture, and fake-location risk signals.
- Dashboard map: open Dashboard to view lead/customer POIs for records with `lat` and `lng`. Marker colors follow each lead's funnel stage color, and clicking a marker shows a lead summary.
- Add Location: in Leads → New Lead, use `Add Location` to search an address on the map and save latitude/longitude with the lead.
- Dashboard funnel tracking: Dashboard shows horizontal conversion funnels that start from `Belum Di Klasifikasi`, with drillable stage bars, lead conversion, estimated amount conversion, sales volume bars, and total market bars.
- Funnel conversion logic is cumulative/aggregate: each step counts leads that have reached that stage or a later stage. Drilldown uses `funnel_min_sequence`, so clicking `Enriched` opens all leads at Enriched or beyond.
- Lead origin dashboard: Dashboard includes a Lead Sources & Channels block that aggregates total leads by source and channel, with each row drilling down to filtered Leads.
- Lead product revenue: Leads → New/Edit Lead includes an Initial Product field. Lead Detail → Revenue → Record Outcome can record product-specific Closed Won/Lost entries, with `new_sales` for the first product and `upsales` for additional products; each outcome stores its own amount.
- Pre-Meeting BANTC Intelligence: Lead detail → Intelligence can generate AI-powered customer intelligence briefs using leads, contacts, WhatsApp context, and Google Grounding. Evaluates BANTC status, generates validation questions, scores meeting readiness, and evaluates product fit.
- AI Usage Tracking: Settings → AI Intelligence → AI Usage tracks real-time token consumption, estimated USD costs, and Google Grounding executions generated by the AI services across the system.
- Meeting BANTC capture: Lead detail → Activities → Log Activity shows Budget, Authority, Needs, Timeline, and Competitor fields when the activity type is `Meeting`; the next meeting preloads the latest BANTC notes for iterative updates.
- Transcript management: Lead detail → Transcripts supports multiple transcripts, each linkable to an Activity. Users can paste text, upload TXT/VTT/SRT, or attach audio/video files; AI analysis summarizes text transcripts and extracts sentiment, intent, objections, buying signals, and next action.
- Professional Services Estimator: Professional Services menu provides a full configuration engine (Categories, Templates, Rate Cards, Complexity Matrix) for calculating service implementation ManDays. Lead Detail → Professional Services tab allows seamless creation of implementation estimates connected directly to the sales lead.
- Lark SSO integration is configured from Settings → Integrations and protected by backend `integrations.manage`; redirect URIs are generated from the active frontend base URL for tenant-aware login flows.
- Lark SSO uses the Lark Custom App OAuth flow: frontend opens the authorization URL, backend stores OAuth `state` in cache, callback exchanges `code` for a user token, resolves Lark user info, persists the Lark identity link, then creates a Laravel Sanctum token before redirecting to the dashboard.
- Lark Base two-way sync is configured from Settings → Integrations → Lark: enter a Base app token, load tables, preview a selected table, manually map Leadsy Leads fields to Lark Base fields, then push Leadsy leads to Base or pull Base records back into Leadsy.
- Mobile Field Sales: `mobile/` provides the Android/iOS field app for sales users. It supports Expo Go testing, lead inbox/detail, one-tap actions, GPS visit clock-in/out, photo evidence, client signature, and visit risk signals.
- Dashboard sales metric contract: Achievement Sales uses `lead_outcomes.deal_size` for Closed Won realization inside the user's target period. Funnel Won uses terminal/pipeline lead membership and `leads.estimated_closing_amount`, so it can intentionally differ unless the funnel contract is changed.
- Revenue tracking: Settings → Users lets admins set Direct Manager, target period, and target revenue. Dashboard Achievement Sales compares target revenue against Closed Won realization for the user's visible hierarchy.
- Hierarchy visibility: regular users see their own leads, managers/admin-like roles see their recursive team, and superadmin sees all leads.

## Quick start — data stores

```bash
docker compose up -d
```

Connection defaults (see `docker-compose.yml`): Postgres `postgres:16` exposed on host `localhost:5435` and mapped to container `5432`, database `leads`, user/password `leads`; Redis `localhost:6382`.

## Docker URL and port contract

A normal `docker compose restart` or container restart must not change the host URLs or ports.

- Container namespace: `leadsy-*`
- Frontend: `http://localhost:3000`
- Backend API: `http://localhost:3001`
- WhatsApp sidecar: `http://localhost:3002`
- PostgreSQL: `localhost:5435`
- Redis: `localhost:6382`

These bindings are intentionally fixed in `docker-compose.yml`. Only change them for an explicit infrastructure update, not as part of routine app work.

## Quick start — backend (Laravel)

Use `scripts/bootstrap-backend.sh` **or** follow `backend/README.md` to create the Laravel 12 project and configure `.env` for Postgres/Redis.

## Quick start — mobile

The mobile app is an Expo app under `mobile/`.

```bash
npm --prefix mobile install
cp mobile/.env.example mobile/.env
npm run mobile:start
```

Use `EXPO_PUBLIC_API_BASE_URL` to point the app at the local backend, LAN backend, or deployed VPS API. Android can be distributed through Google Play/internal testing or signed APK/AAB, while iOS distribution goes through TestFlight or the Apple App Store.

## Deploying with database contents

Schema lives in `backend/database/migrations/`. A deploy snapshot is also committed under `backend/database/snapshots/` for one-time fresh environment imports:

- `leadsy_full_structure_and_data_2026_06_21.sql` — complete PostgreSQL structure + data archive.
- `leadsy_deploy_data_2026_06_21.sql` — public-schema application data imported by the guarded Laravel migration.

Set `IMPORT_LEADSY_DB_SNAPSHOT=true` only on a fresh database where application tables are empty. The snapshot carries encrypted secrets; keep the same `APP_KEY` from the source environment or re-enter AI/Lark credentials after deploy.

## API Integration & Automation

Leadsy provides an API that allows you to push new leads automatically from external platforms (e.g. Lark Base, Zapier, Make).
- **API Documentation**: [docs/api.md](docs/api.md)
- **Token Generation**: You can generate a non-expiring Integration Bearer Token via CLI: `php artisan integration:generate-token your-email@example.com`

## Git Hooks

This repository uses tracked Git hooks under `.githooks/`.

After cloning the repository, configure hooks with:

```bash
git config core.hooksPath .githooks
```

or run:

```bash
npm run setup:githooks
```

The pre-commit hook runs:

```bash
sh scripts/validate-pre-commit.sh
```

That validates the active frontend TypeScript compile, Laravel Pint formatting, PHP syntax, local Docker Compose syntax, and WhatsApp sidecar JavaScript syntax.

The pre-push hook runs:

```bash
sh scripts/validate-pre-push.sh
```

That includes the pre-commit checks plus the active frontend production build, Composer manifest validation, and production Docker Compose syntax.

Audited exceptions:

- `npm --prefix frontend run lint` currently fails on pre-existing legacy `@typescript-eslint/no-explicit-any` and JSX escaping violations. It is not disabled in ESLint and should be fixed before lint becomes a blocking hook gate.
- `cd backend && php artisan test` currently requires PostgreSQL on `localhost:5435`; without the local Docker database running, the suite fails during database connection setup. The hook uses PHP syntax and formatting checks as the database-independent backend gate.

## Documentation

- Long-term roadmap: `docs/strategy/leadsy-beyond-sharecrm-roadmap.md`
- Active focus plan: `docs/strategy/lead-generator-intelligence-focus.md`
- Integration Module Phase 1: `docs/strategy/integration-module-phase-1.md`
- Integration platform credential matrix: `docs/strategy/integration-platform-credential-matrix.md`
- Phase 1 plan: `docs/execution/phase-1/plan.md`
- Decisions (append-only): `docs/execution/decisions.md`
