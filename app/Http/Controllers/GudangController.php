<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Aplikasi Staff Gudang: login, barang masuk, barang keluar, barang rusak,
 * stock opname (termasuk koreksi stok, pengganti fitur Adjustment), dan pencarian lokasi rak.
 * Setiap perubahan stok dilakukan di dalam transaksi database (semua berhasil atau semua dibatalkan).
 */
class GudangController extends Controller
{
    protected function gagal(string $pesan, int $kode = 422): JsonResponse
    {
        return response()->json(['message' => $pesan], $kode);
    }

    private function sekarang(): string
    {
        return Carbon::now('Asia/Jakarta')->format('Y-m-d H:i:s');
    }

    protected function uid(Request $r): int
    {
        return (int) $r->session()->get('uid');
    }

    // ---------------------------------------------------------------- AKUN

    public function login(Request $r): JsonResponse
    {
        $username = trim((string) $r->input('username'));
        $password = (string) $r->input('password');
        $row = DB::table('staff_gudang')->where('username', $username)->first();

        if ($row && Hash::check($password, $row->password)) {
            $r->session()->regenerate();
            $r->session()->put(['role' => 'gudang', 'uid' => (int) $row->id_staff_gudang, 'nama' => $row->nama_lengkap]);

            return response()->json(['role' => 'gudang', 'id' => (int) $row->id_staff_gudang, 'nama' => $row->nama_lengkap]);
        }

        return $this->gagal('Username atau password tidak cocok. Periksa lagi lalu coba masuk kembali.');
    }

    public function me(Request $r): JsonResponse
    {
        if ($r->session()->get('role') !== 'gudang') {
            return $this->gagal('Belum login.', 401);
        }

        return response()->json([
            'role' => 'gudang',
            'id' => $this->uid($r),
            'nama' => $r->session()->get('nama'),
        ]);
    }

    // ---------------------------------------------------------------- DATA

    public function data(Request $r): JsonResponse
    {
        $uid = $this->uid($r);

        $produk = DB::table('produk')
            ->join('warna', 'warna.id_warna', '=', 'produk.id_warna')
            ->join('ukuran', 'ukuran.id_ukuran', '=', 'produk.id_ukuran')
            ->select('produk.id_produk as id', 'produk.sku', 'produk.nama_model as nama', 'warna.nama_warna as warna', 'ukuran.nama_ukuran as ukuran')
            ->orderBy('produk.nama_model')->get()
            ->map(fn ($x) => ['id' => (int) $x->id, 'sku' => $x->sku, 'nama' => $x->nama, 'warna' => $x->warna, 'ukuran' => $x->ukuran])
            ->all();

        $terisi = DB::table('stok_lokasi')->select('id_lokasi', DB::raw('SUM(qty) as total'))->groupBy('id_lokasi')->pluck('total', 'id_lokasi');
        $lok = DB::table('lokasi_rak')->orderBy('kode_rak')->get()
            ->map(fn ($x) => ['id' => (int) $x->id_lokasi, 'kode' => $x->kode_rak, 'kap' => (int) $x->kapasitas, 'terisi' => (int) $terisi->get($x->id_lokasi, 0)])
            ->all();

        $tertua = $this->tglTertua();
        $stok = DB::table('stok_lokasi')->select('id_produk as p', 'id_lokasi as l', 'qty as q')->get()
            ->map(fn ($x) => ['p' => (int) $x->p, 'l' => (int) $x->l, 'q' => (int) $x->q, 'tm' => $tertua[$x->p . '-' . $x->l] ?? null])->all();

        $kategori = DB::table('kategori_rusak')->orderBy('id_kategori_rusak')->get()
            ->map(fn ($x) => ['id' => (int) $x->id_kategori_rusak, 'n' => $x->jenis_kerusakan])->all();
        $tindak = DB::table('tindak_lanjut')->orderBy('id_tindak_lanjut')->get()
            ->map(fn ($x) => ['id' => (int) $x->id_tindak_lanjut, 'n' => $x->nama_tindakan])->all();

        // Aktivitas terakhir milik staf yang sedang login
        $ambil = function (string $tabel, string $jenis, string $kolomQty) use ($uid) {
            return DB::table($tabel)
                ->join('produk', 'produk.id_produk', '=', "$tabel.id_produk")
                ->join('lokasi_rak', 'lokasi_rak.id_lokasi', '=', "$tabel.id_lokasi")
                ->where("$tabel.id_staff_gudang", $uid)
                ->orderByDesc("$tabel.tanggal")->limit(15)
                ->select("$tabel.tanggal as t", 'produk.nama_model as nama', 'produk.sku', 'lokasi_rak.kode_rak as rak', "$tabel.$kolomQty as q", DB::raw("'$jenis' as jenis"))
                ->get();
        };
        $riwayat = $ambil('inbound', 'Masuk', 'qty')
            ->concat($ambil('outbound', 'Keluar', 'qty'))
            ->concat($ambil('barang_rusak', 'Rusak', 'qty'))
            ->concat($ambil('stock_opname', 'Opname', 'selisih'))
            ->sortByDesc('t')->take(15)->values()
            ->map(fn ($x) => ['t' => $x->t, 'jenis' => $x->jenis, 'nama' => $x->nama, 'sku' => $x->sku, 'rak' => $x->rak, 'q' => (int) $x->q])
            ->all();

        // Batch stok (FIFO per rak). Dipakai untuk membaca QR batch dan stock opname per batch.
        $batch = DB::table('batch_stok')
            ->orderBy('tgl_masuk')->orderBy('id_batch')->get()
            ->map(fn ($x) => [
                'id' => (int) $x->id_batch, 'kode' => self::kodeBatch((int) $x->id_batch),
                'p' => (int) $x->id_produk, 'l' => (int) $x->id_lokasi, 't' => $x->tgl_masuk,
                'qa' => (int) $x->qty_awal, 'q' => (int) $x->qty_sisa, 'src' => $x->sumber,
            ])->all();

        // Riwayat stock opname (semua staf), ditampilkan di dalam menu Stock Opname
        $opname = DB::table('stock_opname as o')
            ->join('produk', 'produk.id_produk', '=', 'o.id_produk')
            ->join('lokasi_rak', 'lokasi_rak.id_lokasi', '=', 'o.id_lokasi')
            ->join('staff_gudang as s', 's.id_staff_gudang', '=', 'o.id_staff_gudang')
            ->leftJoin('batch_stok as b', 'b.id_batch', '=', 'o.id_batch')
            ->orderByDesc('o.tanggal')->orderByDesc('o.id_opname')->limit(200)
            ->select('o.id_opname', 'o.tanggal', 'o.id_batch', 'o.stok_sistem', 'o.stok_fisik', 'o.selisih', 'o.alasan',
                'produk.sku', 'produk.nama_model', 'lokasi_rak.kode_rak', 's.nama_lengkap', 'b.tgl_masuk')
            ->get()
            ->map(fn ($x) => [
                'id' => (int) $x->id_opname, 't' => $x->tanggal, 'rak' => $x->kode_rak, 'by' => $x->nama_lengkap,
                'sku' => $x->sku, 'nama' => $x->nama_model,
                'batch' => $x->id_batch === null ? null : self::kodeBatch((int) $x->id_batch), 'tm' => $x->tgl_masuk,
                'sis' => (int) $x->stok_sistem, 'fis' => (int) $x->stok_fisik, 'sel' => (int) $x->selisih,
                'ket' => (string) $x->alasan,
            ])->all();

        return response()->json(compact('produk', 'lok', 'stok', 'kategori', 'tindak', 'riwayat', 'batch', 'opname'));
    }

    // ------------------------------------------------------- CARI LOKASI RAK

    public function cari(Request $r): JsonResponse
    {
        $kata = mb_strtolower(trim((string) $r->query('q')));
        if ($kata === '') {
            return $this->gagal('Isi SKU terlebih dahulu.');
        }

        $produk = DB::table('produk')
            ->join('warna', 'warna.id_warna', '=', 'produk.id_warna')
            ->join('ukuran', 'ukuran.id_ukuran', '=', 'produk.id_ukuran')
            ->where(function ($q) use ($kata) {
                $q->whereRaw('LOWER(produk.sku) LIKE ?', ["%$kata%"])
                    ->orWhereRaw('LOWER(produk.nama_model) LIKE ?', ["%$kata%"]);
            })
            ->select('produk.id_produk', 'produk.sku', 'produk.nama_model', 'warna.nama_warna', 'ukuran.nama_ukuran')
            ->limit(10)->get();

        $hasil = [];
        foreach ($produk as $p) {
            $tertua = $this->tglTertua((int) $p->id_produk);
            $rak = DB::table('stok_lokasi')
                ->join('lokasi_rak', 'lokasi_rak.id_lokasi', '=', 'stok_lokasi.id_lokasi')
                ->where('stok_lokasi.id_produk', $p->id_produk)->where('stok_lokasi.qty', '>', 0)
                ->select('lokasi_rak.kode_rak as kode', 'stok_lokasi.qty as qty', 'stok_lokasi.id_lokasi as l')->get()
                ->map(fn ($x) => (object) ['kode' => $x->kode, 'qty' => $x->qty, 'tgl' => $tertua[$p->id_produk . '-' . $x->l] ?? null])
                // FIFO: rak dengan barang paling lama di urutan pertama
                ->sortBy(fn ($x) => $x->tgl ?? '9999')->values();

            if ($rak->isNotEmpty()) {
                $hasil[] = [
                    'sku' => $p->sku, 'nama' => $p->nama_model, 'warna' => $p->nama_warna, 'ukuran' => $p->nama_ukuran,
                    'total' => (int) $rak->sum('qty'),
                    'rak' => $rak->map(fn ($x) => ['kode' => $x->kode, 'qty' => (int) $x->qty, 'tgl' => $x->tgl])->all(),
                ];
            }
        }

        return response()->json(['hasil' => $hasil]);
    }

    // --------------------------------------------------- FUNGSI BANTU STOK

    private function stokSaatIni(int $p, int $l): int
    {
        return (int) (DB::table('stok_lokasi')->where('id_produk', $p)->where('id_lokasi', $l)->lockForUpdate()->value('qty') ?? 0);
    }

    private function terisi(int $l): int
    {
        return (int) DB::table('stok_lokasi')->where('id_lokasi', $l)->sum('qty');
    }

    private function setStok(int $p, int $l, int $qty): void
    {
        $q = DB::table('stok_lokasi')->where('id_produk', $p)->where('id_lokasi', $l);
        if ($q->exists()) {
            $q->update(['qty' => $qty]);
        } else {
            DB::table('stok_lokasi')->insert(['id_produk' => $p, 'id_lokasi' => $l, 'qty' => $qty]);
        }
    }

    // ------------------------------------------------- BATCH STOK (FIFO)

    /**
     * Tanggal masuk batch tertua yang masih bersisa, per "id_produk-id_lokasi".
     * Dipakai aplikasi untuk mengurutkan rak secara FIFO.
     */
    private function tglTertua(?int $p = null): array
    {
        $q = DB::table('batch_stok')->where('qty_sisa', '>', 0)
            ->select('id_produk', 'id_lokasi', DB::raw('MIN(tgl_masuk) as tm'))
            ->groupBy('id_produk', 'id_lokasi');
        if ($p !== null) {
            $q->where('id_produk', $p);
        }

        return $q->get()->mapWithKeys(fn ($x) => [$x->id_produk . '-' . $x->id_lokasi => $x->tm])->all();
    }

    /** Kode batch yang dicetak di QR, mis. id 123 -> "B000123". */
    public static function kodeBatch(int $id): string
    {
        return 'B' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /** Membuat batch baru (barang masuk, atau stok bertambah karena opname). Mengembalikan id_batch. */
    private function tambahBatch(int $p, int $l, int $qty, string $sumber, ?int $idInbound = null, ?string $tgl = null): int
    {
        return (int) DB::table('batch_stok')->insertGetId([
            'id_produk' => $p, 'id_lokasi' => $l, 'id_inbound' => $idInbound,
            'tgl_masuk' => $tgl ?? $this->sekarang(), 'qty_awal' => $qty, 'qty_sisa' => $qty, 'sumber' => $sumber,
        ]);
    }

    /**
     * Mengambil batch tertentu (hasil scan QR batch) dan memastikan batch itu milik produk dan rak yang dipilih.
     * Mengembalikan baris batch (terkunci) atau null.
     */
    private function batchDipilih(int $b, int $p, int $l): ?object
    {
        if ($b < 1) {
            return null;
        }

        return DB::table('batch_stok')->where('id_batch', $b)->where('id_produk', $p)->where('id_lokasi', $l)
            ->lockForUpdate()->first();
    }

    /**
     * Mengurangi stok mulai dari batch yang di-scan (bila ada), sisanya FIFO dari batch paling lama.
     * Format rincian sama dengan ambilFifo().
     */
    private function ambilDariBatch(int $p, int $l, int $qty, ?object $batch): array
    {
        $rincian = [];
        if ($batch !== null && (int) $batch->qty_sisa > 0) {
            $ambil = min($qty, (int) $batch->qty_sisa);
            DB::table('batch_stok')->where('id_batch', $batch->id_batch)->update(['qty_sisa' => (int) $batch->qty_sisa - $ambil]);
            $rincian[] = ['id_batch' => (int) $batch->id_batch, 'id_inbound' => $batch->id_inbound === null ? null : (int) $batch->id_inbound, 'tgl' => $batch->tgl_masuk, 'qty' => $ambil];
            $qty -= $ambil;
        }
        if ($qty > 0) {
            $rincian = array_merge($rincian, $this->ambilFifo($p, $l, $qty));
        }

        return array_map(fn ($x) => $x + ['kode' => self::kodeBatch($x['id_batch'])], $rincian);
    }

    /**
     * Mengurangi stok dari batch paling lama di rak ini lebih dulu (FIFO), bisa melewati beberapa batch.
     * Mengembalikan rincian batch yang terpakai: [['id_batch', 'id_inbound', 'tgl', 'qty'], ...].
     */
    private function ambilFifo(int $p, int $l, int $qty): array
    {
        $batch = DB::table('batch_stok')
            ->where('id_produk', $p)->where('id_lokasi', $l)->where('qty_sisa', '>', 0)
            ->orderBy('tgl_masuk')->orderBy('id_batch')
            ->lockForUpdate()->get();

        $rincian = [];
        foreach ($batch as $b) {
            if ($qty <= 0) {
                break;
            }
            $ambil = min($qty, (int) $b->qty_sisa);
            DB::table('batch_stok')->where('id_batch', $b->id_batch)->update(['qty_sisa' => (int) $b->qty_sisa - $ambil]);
            $rincian[] = ['id_batch' => (int) $b->id_batch, 'id_inbound' => $b->id_inbound === null ? null : (int) $b->id_inbound, 'tgl' => $b->tgl_masuk, 'qty' => $ambil];
            $qty -= $ambil;
        }

        return $rincian;
    }

    /**
     * Menjaga total qty_sisa batch sama dengan stok_lokasi sebelum transaksi.
     * Kalau ada selisih (mis. data lama), selisih plus dibuat batch 'awal', selisih minus diambil FIFO.
     */
    private function samakanBatch(int $p, int $l, int $stok): void
    {
        $sisa = (int) DB::table('batch_stok')->where('id_produk', $p)->where('id_lokasi', $l)->lockForUpdate()->sum('qty_sisa');
        if ($stok > $sisa) {
            $this->tambahBatch($p, $l, $stok - $sisa, 'awal');
        } elseif ($stok < $sisa) {
            $this->ambilFifo($p, $l, $sisa - $stok);
        }
    }

    /** Memastikan produk dan rak yang dipilih ada. Mengembalikan pesan error atau null. */
    private function cekPilihan(int $p, int $l): ?string
    {
        if (!DB::table('produk')->where('id_produk', $p)->exists()) {
            return 'Pilih produk terlebih dahulu.';
        }
        if (!DB::table('lokasi_rak')->where('id_lokasi', $l)->exists()) {
            return 'Pilih lokasi rak terlebih dahulu.';
        }

        return null;
    }

    private function selesai(array $h, string $pesanOk = ''): JsonResponse
    {
        return isset($h['gagal']) ? $this->gagal($h['gagal']) : response()->json($h + ['ok' => true]);
    }

    // ------------------------------------------------------- BARANG MASUK

    public function inbound(Request $r): JsonResponse
    {
        $p = (int) $r->input('p');
        $l = (int) $r->input('l');
        $q = (int) $r->input('q');
        $uid = $this->uid($r);

        if ($pesan = $this->cekPilihan($p, $l)) {
            return $this->gagal($pesan);
        }
        if ($q < 1) {
            return $this->gagal('Jumlah harus lebih dari 0.');
        }

        $h = DB::transaction(function () use ($p, $l, $q, $uid) {
            $rak = DB::table('lokasi_rak')->where('id_lokasi', $l)->lockForUpdate()->first();
            $sisa = max(0, (int) $rak->kapasitas - $this->terisi($l));
            if ($q > $sisa) {
                return ['gagal' => "Rak {$rak->kode_rak} hanya muat {$sisa} pcs lagi."];
            }

            $ada = $this->stokSaatIni($p, $l);
            $this->samakanBatch($p, $l, $ada);
            $idInbound = DB::table('inbound')->insertGetId([
                'id_produk' => $p, 'id_lokasi' => $l, 'id_staff_gudang' => $uid, 'qty' => $q, 'tanggal' => $this->sekarang(),
            ]);
            $idBatch = $this->tambahBatch($p, $l, $q, 'inbound', (int) $idInbound);
            $this->setStok($p, $l, $ada + $q);

            // Kode batch untuk label QR (dicetak dari web: Inventory > Batch / FIFO)
            return ['batch' => self::kodeBatch($idBatch), 'id_batch' => $idBatch];
        });

        return $this->selesai($h);
    }

    // ------------------------------------------------------ BARANG KELUAR

    public function outbound(Request $r): JsonResponse
    {
        $p = (int) $r->input('p');
        $l = (int) $r->input('l');
        $q = (int) $r->input('q');
        $b = (int) $r->input('b'); // opsional: batch dari hasil scan QR batch
        $uid = $this->uid($r);

        if ($pesan = $this->cekPilihan($p, $l)) {
            return $this->gagal($pesan);
        }
        if ($q < 1) {
            return $this->gagal('Jumlah harus lebih dari 0.');
        }

        $h = DB::transaction(function () use ($p, $l, $q, $b, $uid) {
            $rak = DB::table('lokasi_rak')->where('id_lokasi', $l)->lockForUpdate()->first();
            $ada = $this->stokSaatIni($p, $l);
            if ($q > $ada) {
                return ['gagal' => "Stok tidak cukup. Tersedia {$ada} pcs di rak {$rak->kode_rak}."];
            }

            $this->samakanBatch($p, $l, $ada);
            $batch = $this->batchDipilih($b, $p, $l);
            if ($b > 0 && $batch === null) {
                return ['gagal' => "Batch " . self::kodeBatch($b) . " bukan milik produk ini di rak {$rak->kode_rak}."];
            }
            $fifo = $this->ambilDariBatch($p, $l, $q, $batch);
            DB::table('outbound')->insert([
                'id_produk' => $p, 'id_lokasi' => $l, 'id_staff_gudang' => $uid, 'qty' => $q, 'tanggal' => $this->sekarang(),
            ]);
            $this->setStok($p, $l, $ada - $q);

            return ['fifo' => $fifo];
        });

        return $this->selesai($h);
    }

    // ------------------------------------------------------- BARANG RUSAK

    public function rusak(Request $r): JsonResponse
    {
        $p = (int) $r->input('p');
        $l = (int) $r->input('l');
        $b = (int) $r->input('b'); // batch (tanggal masuk) barang yang rusak, wajib
        $q = (int) $r->input('q');
        $k = (int) $r->input('k');
        $f = (int) $r->input('f');
        $ket = trim((string) $r->input('ket'));
        $uid = $this->uid($r);

        if ($pesan = $this->cekPilihan($p, $l)) {
            return $this->gagal($pesan);
        }
        if ($b < 1) {
            return $this->gagal('Pilih batch (tanggal masuk) barang yang rusak.');
        }
        if ($q < 1) {
            return $this->gagal('Jumlah harus lebih dari 0.');
        }
        if (!DB::table('kategori_rusak')->where('id_kategori_rusak', $k)->exists() || !DB::table('tindak_lanjut')->where('id_tindak_lanjut', $f)->exists()) {
            return $this->gagal('Pilih jenis kerusakan dan tindak lanjut.');
        }
        if ($ket === '') {
            return $this->gagal('Keterangan kerusakan wajib diisi.');
        }

        $h = DB::transaction(function () use ($p, $l, $b, $q, $k, $f, $ket, $uid) {
            $rak = DB::table('lokasi_rak')->where('id_lokasi', $l)->lockForUpdate()->first();
            $ada = $this->stokSaatIni($p, $l);
            $this->samakanBatch($p, $l, $ada);

            $batch = $this->batchDipilih($b, $p, $l);
            $kode = self::kodeBatch($b);
            if ($batch === null) {
                return ['gagal' => "Batch {$kode} bukan milik produk ini di rak {$rak->kode_rak}."];
            }
            if ($q > (int) $batch->qty_sisa) {
                return ['gagal' => "Batch {$kode} hanya bersisa {$batch->qty_sisa} pcs."];
            }

            // Hanya batch yang dipilih yang berkurang (tidak FIFO), supaya jelas barang tanggal masuk mana yang rusak.
            DB::table('batch_stok')->where('id_batch', $b)->update(['qty_sisa' => (int) $batch->qty_sisa - $q]);
            DB::table('barang_rusak')->insert([
                'id_produk' => $p, 'id_lokasi' => $l, 'id_batch' => $b, 'id_kategori_rusak' => $k, 'id_tindak_lanjut' => $f,
                'id_inbound' => $batch->id_inbound, 'id_outbound' => null, 'id_staff_gudang' => $uid,
                'qty' => $q, 'keterangan' => $ket, 'tanggal' => $this->sekarang(),
            ]);
            $this->setStok($p, $l, $ada - $q);

            return ['batch' => $kode, 'tgl_masuk' => $batch->tgl_masuk];
        });

        return $this->selesai($h);
    }

    // ------------------------------------------------------- STOCK OPNAME

    /**
     * Stock opname per rak dan per batch (fitur Adjustment sudah digabung ke sini).
     *
     * Body: l = id rak,
     *   items = [{b: id_batch, fisik: hasil hitung, ket: catatan}, ...]   batch yang tercatat di rak itu
     *   baru  = [{p: id_produk, fisik: jumlah, ket: catatan}, ...]       barang yang ditemukan tapi belum tercatat di rak
     * Catatan wajib diisi untuk setiap baris yang ada selisihnya.
     * Setiap baris disimpan ke tabel stock_opname bersama id_batch-nya, dengan waktu yang sama (satu sesi opname).
     */
    public function opname(Request $r): JsonResponse
    {
        $l = (int) $r->input('l');
        $items = is_array($r->input('items')) ? $r->input('items') : [];
        $baru = is_array($r->input('baru')) ? $r->input('baru') : [];
        $uid = $this->uid($r);

        if (!DB::table('lokasi_rak')->where('id_lokasi', $l)->exists()) {
            return $this->gagal('Pilih lokasi rak terlebih dahulu.');
        }
        if (count($items) + count($baru) === 0) {
            return $this->gagal('Belum ada barang yang dihitung di rak ini.');
        }

        $angka = function ($v): ?int {
            $t = trim((string) $v);

            return preg_match('/^\d+$/', $t) ? (int) $t : null;
        };

        // Validasi isian dulu (sebelum membuka transaksi)
        $dataItem = [];
        $sudah = [];
        foreach ($items as $x) {
            $idb = (int) ($x['b'] ?? 0);
            if (isset($sudah[$idb])) {
                return $this->gagal('Batch ' . self::kodeBatch($idb) . ' terkirim dua kali.');
            }
            $sudah[$idb] = true;
            $fisik = $angka($x['fisik'] ?? '');
            if ($fisik === null) {
                return $this->gagal('Isi hasil hitung fisik setiap batch dengan angka 0 atau lebih.');
            }
            $dataItem[] = ['b' => (int) ($x['b'] ?? 0), 'fisik' => $fisik, 'ket' => trim((string) ($x['ket'] ?? ''))];
        }
        $dataBaru = [];
        foreach ($baru as $x) {
            $fisik = $angka($x['fisik'] ?? '');
            $p = (int) ($x['p'] ?? 0);
            $ket = trim((string) ($x['ket'] ?? ''));
            if (!DB::table('produk')->where('id_produk', $p)->exists()) {
                return $this->gagal('Pilih produk untuk barang tambahan.');
            }
            if ($fisik === null || $fisik < 1) {
                return $this->gagal('Jumlah barang tambahan harus lebih dari 0.');
            }
            if ($ket === '') {
                return $this->gagal('Catatan wajib diisi untuk barang yang belum tercatat di rak.');
            }
            $dataBaru[] = ['p' => $p, 'fisik' => $fisik, 'ket' => $ket];
        }

        $h = DB::transaction(function () use ($l, $dataItem, $dataBaru, $uid) {
            $rak = DB::table('lokasi_rak')->where('id_lokasi', $l)->lockForUpdate()->first();
            $tgl = $this->sekarang();

            // Samakan batch dengan stok_lokasi untuk semua produk di rak ini (data lama).
            foreach (DB::table('stok_lokasi')->where('id_lokasi', $l)->lockForUpdate()->get() as $s) {
                $this->samakanBatch((int) $s->id_produk, $l, (int) $s->qty);
            }

            // Hitung selisih setiap batch berdasarkan data server terbaru.
            $baris = [];
            $total = 0;
            foreach ($dataItem as $x) {
                $b = DB::table('batch_stok')->where('id_batch', $x['b'])->where('id_lokasi', $l)->lockForUpdate()->first();
                if ($b === null) {
                    return ['gagal' => 'Batch ' . self::kodeBatch($x['b']) . " tidak ada di rak {$rak->kode_rak}. Muat ulang data lalu coba lagi."];
                }
                $selisih = $x['fisik'] - (int) $b->qty_sisa;
                if ($selisih !== 0 && $x['ket'] === '') {
                    return ['gagal' => 'Catatan wajib diisi untuk batch ' . self::kodeBatch((int) $b->id_batch) . " (selisih {$selisih} pcs)."];
                }
                $baris[] = ['batch' => $b, 'fisik' => $x['fisik'], 'selisih' => $selisih, 'ket' => $x['ket']];
                $total += $selisih;
            }
            foreach ($dataBaru as $x) {
                $total += $x['fisik'];
            }

            if ($this->terisi($l) + $total > (int) $rak->kapasitas) {
                return ['gagal' => "Hasil hitung melebihi kapasitas rak {$rak->kode_rak} ({$rak->kapasitas} pcs)."];
            }

            $berubah = [];
            foreach ($baris as $x) {
                $b = $x['batch'];
                $p = (int) $b->id_produk;
                $berubah[$p] = true;
                if ($x['fisik'] <= (int) $b->qty_awal) {
                    DB::table('batch_stok')->where('id_batch', $b->id_batch)->update(['qty_sisa' => $x['fisik']]);
                } else {
                    // Lebih banyak dari jumlah awal batch: sisa batch penuh, kelebihannya jadi batch 'opname'
                    // dengan tanggal masuk yang sama (barangnya berlabel QR batch ini).
                    DB::table('batch_stok')->where('id_batch', $b->id_batch)->update(['qty_sisa' => (int) $b->qty_awal]);
                    $this->tambahBatch($p, $l, $x['fisik'] - (int) $b->qty_awal, 'opname', null, $b->tgl_masuk);
                }
                DB::table('stock_opname')->insert([
                    'id_produk' => $p, 'id_lokasi' => $l, 'id_batch' => (int) $b->id_batch, 'id_staff_gudang' => $uid,
                    'stok_sistem' => (int) $b->qty_sisa, 'stok_fisik' => $x['fisik'], 'selisih' => $x['selisih'],
                    'alasan' => $x['ket'] === '' ? null : $x['ket'], 'tanggal' => $tgl,
                ]);
            }

            foreach ($dataBaru as $x) {
                $idBatch = $this->tambahBatch($x['p'], $l, $x['fisik'], 'opname', null, $tgl);
                $berubah[$x['p']] = true;
                DB::table('stock_opname')->insert([
                    'id_produk' => $x['p'], 'id_lokasi' => $l, 'id_batch' => $idBatch, 'id_staff_gudang' => $uid,
                    'stok_sistem' => 0, 'stok_fisik' => $x['fisik'], 'selisih' => $x['fisik'],
                    'alasan' => $x['ket'], 'tanggal' => $tgl,
                ]);
            }

            // Stok per produk di rak = jumlah sisa semua batch-nya.
            foreach (array_keys($berubah) as $p) {
                $sisa = (int) DB::table('batch_stok')->where('id_produk', $p)->where('id_lokasi', $l)->sum('qty_sisa');
                $this->setStok($p, $l, $sisa);
            }

            return ['selisih' => $total, 'baris' => count($baris) + count($dataBaru)];
        });

        return $this->selesai($h);
    }
}
