@extends('layouts.app')

@section('title', 'Kelola Stok')
@section('heading', 'Kelola Stok')
@section('description', 'Tambahkan stok atau kurangi stok karena koreksi, kerusakan, atau penggunaan lain.')

@section('content')
    <div class="manager-workspace manager-workspace-wide">
        <section class="panel manager-form">
            <h2>Penyesuaian stok</h2>
            <p class="panel-hint">Pilih Masuk untuk menambah stok atau Keluar untuk mengurangi stok.</p>
            @if ($bahans->isEmpty())
                <p class="empty-state">Belum ada bahan. Tambahkan bahan sebelum mencatat stok masuk.</p>
            @else
                <form method="POST" action="{{ route('manajer.stok-masuk.simpan') }}" class="stack-form">
                    @csrf
                    <label>Tanggal<input type="date" name="tanggal" value="{{ now()->toDateString() }}" required></label>
                    <label>Bahan<select name="bahan_id" required>@foreach ($bahans as $bahan)<option value="{{ $bahan->id }}">{{ $bahan->nama_bahan }}</option>@endforeach</select></label>
                    <label>Jenis penyesuaian
                        <select name="jenis" required>
                            <option value="Masuk">Masuk (tambah stok)</option>
                            <option value="Keluar">Keluar (kurangi stok)</option>
                        </select>
                    </label>
                    <label>Jumlah (satuan bahan)<input type="number" name="jumlah" min="1" step="1" required></label>
                    <small>Pengurangan tidak boleh melebihi stok yang tersedia.</small>
                    <button class="button button-primary" type="submit">Simpan Penyesuaian</button>
                </form>
            @endif
        </section>
        <section class="panel">
            <div class="panel-head"><div><h2>Riwayat stok masuk</h2><p class="panel-hint">Penerimaan bahan tercatat oleh Manajer.</p></div></div>
            <div class="table-wrap"><table>
                <thead><tr><th>Tanggal</th><th>Bahan</th><th>Jumlah</th><th>Dicatat oleh</th></tr></thead>
                <tbody>
                @forelse ($riwayat as $item)
                    <tr><td>{{ \Carbon\Carbon::parse($item->tanggal)->format('d-m-Y') }}</td><td>{{ $item->bahan->nama_bahan }}</td><td>{{ \App\Support\QuantityFormatter::format((float) $item->jumlah) }} {{ $item->bahan->satuan }}</td><td>{{ $item->user->nama }}</td></tr>
                @empty
                    <tr><td colspan="4" class="empty-state">Belum ada catatan stok masuk.</td></tr>
                @endforelse
                </tbody>
            </table></div>
            @if ($riwayat->hasPages())<div class="pagination">{{ $riwayat->links() }}</div>@endif
        </section>
    </div>
@endsection
