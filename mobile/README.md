# Leadsy Mobile (Android & iOS) — Native NFC e-Money Shell

Proyek **Capacitor** ini membungkus aplikasi web **Leadsy (`https://leadsy.tech`)** menjadi aplikasi native Android & iOS dengan plugin native **`LeadsyEmoneyNfc`** untuk membaca kartu e-Money Indonesia (**Mandiri e-Money**, **BCA Flazz Gen 2**, **BNI TapCash**, dan **BRI BRIZZI**).

> Karena aplikasi ini memuat UI web live dari `https://leadsy.tech`, setiap pembaruan UI/API di web Leadsy otomatis langsung muncul di HP tanpa perlu rebuild APK/IPA (rebuild hanya dibutuhkan jika kode plugin native di `mobile/native-src/` berubah).

---

## 1. Cara Tercepat Mendapatkan APK Android (1-Klik via GitHub Actions)

Tidak perlu install Android Studio di laptop untuk uji pilot:
1. Buka tab **Actions** di repository GitHub `virtuenet-prasetia/leadsy`.
2. Pilih workflow **`Build Leadsy Mobile Android APK`**.
3. Klik **Run workflow** (default server: `https://leadsy.tech`).
4. Setelah selesai (~3–5 menit), unduh artifact **`leadsy-mobile-android-apk`** (`app-debug.apk`) dan install langsung ke HP Android tim sales.

---

## 2. Build Lokal di Laptop (Android Studio)

Prasyarat: Node.js 20+, JDK 17, dan Android Studio (Android SDK API 34).

```bash
cd mobile
npm install
npx cap add android
chmod +x scripts/apply-native-plugins.sh
./scripts/apply-native-plugins.sh
npx cap sync android

# Build APK Debug via Gradle
npm run build:android:debug
# Output: mobile/android/app/build/outputs/apk/debug/app-debug.apk

# Atau buka di Android Studio
npm run open:android
```

---

## 3. Checklist Uji Fisik 4 Kartu Bank (Android Pilot)

1. Install APK di HP Android ber-NFC dan aktifkan NFC di Pengaturan HP.
2. Login ke Leadsy, buka menu **Finance Hub → e-Money & Expenses**.
3. Pastikan banner status menampilkan **`NFC Hardware Ready`**.
4. Klik **Tap e-Money (NFC)**, centang **Diagnostic APDU Meta**, lalu tempelkan satu per satu:
   - **Mandiri e-Money** (cek No. Kartu masked, Saldo, dan Riwayat Transaksi).
   - **BCA Flazz Gen 2** (pastikan kartu berlogo NFC/Wi-Fi).
   - **BNI TapCash** (cek Saldo & Riwayat Transaksi).
   - **BRI BRIZZI** (cek Saldo & gunakan mode *Selisih Saldo Tap Awal → Tap Akhir* bila log transaksi terkunci).
5. Jika ada batch kartu tertentu yang gagal terbaca, kirimkan hasil `raw_apdu_meta` dari pesan diagnostic agar byte APDU di `IndonesianEmoneyParser.kt` dapat langsung dikalibrasi.

---

## 4. Persiapan Paralel iOS (Apple Developer & TestFlight)

Struktur plugin Swift CoreNFC (`mobile/native-src/ios/Plugins/LeadsyEmoneyNfcPlugin.swift`) sudah siap pakai. Langkah aktivasi iOS:

1. **Daftar Apple Developer Program ($99/tahun):**
   - **Organization (atas nama PT):** Siapkan **D-U-N-S Number** PT (proses verifikasi ~1–2 minggu).
   - **Individual (pilot cepat):** Biasanya aktif dalam 24–48 jam.
2. **Generate & Konfigurasi Project iOS (di Mac dengan Xcode):**
   ```bash
   cd mobile
   npm install
   npx cap add ios
   ./scripts/apply-native-plugins.sh
   npx cap sync ios
   npm run open:ios
   ```
3. **Di Xcode:**
   - Pilih target **App → Signing & Capabilities** → pilih Team Apple Developer Anda.
   - Klik **+ Capability** → tambahkan **Near Field Communication Tag Reading**.
   - Gabungkan isi `native-src/ios/Info.plist.snippet.xml` ke `ios/App/App/Info.plist` (berisi `NFCReaderUsageDescription` dan daftar AID 4 bank).
   - Pastikan file entitlements memuat `TAG` seperti pada `native-src/ios/App.entitlements.template`.
   - Tambahkan `Plugins/LeadsyEmoneyNfcPlugin.swift` dan `LeadsyEmoneyNfcPlugin.m` ke target Build Phases di Xcode.
4. **Distribusi ke iPhone Tim:**
   - **Product → Archive → Distribute App → TestFlight & App Store** → undang email Apple ID tim via TestFlight (tanpa perlu review App Store penuh untuk Internal Testing!).
