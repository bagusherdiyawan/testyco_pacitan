<x-filament-panels::page>
    @php
        $allowed = $erpContext['allowed_sections'] ?? array_keys(\App\Modules\Manufacturing\Presentation\ErpController::SECTIONS);
        $steps = array_values(array_filter(
            \App\Modules\Manufacturing\Application\ErpSummaryPresenter::steps(),
            fn ($s) => in_array($s['key'], $allowed, true),
        ));
        $monitors = array_filter(
            \App\Modules\Manufacturing\Application\ErpSummaryPresenter::monitors(),
            fn ($label, $key) => in_array($key, $allowed, true),
            ARRAY_FILTER_USE_BOTH,
        );
        $pendingState = $this->getPendingState();
    @endphp

    <div class="ty-stack">
        @if($pendingState)
            <div class="ty-alert ty-alert--warn">
                <div>
                    <strong>Hasil Belum Pasti · {{ $pendingState['form']['label'] ?? 'Permintaan ERP' }}</strong>
                    <span>Permintaan dibekukan dengan UUID aman agar tidak terjadi pencatatan ganda. Klik tombol di kanan untuk mengulangi permintaan yang sama.</span>
                </div>
                <x-filament::button color="warning" wire:click="retryPending">
                    Ulangi Permintaan yang Sama
                </x-filament::button>
            </div>
        @endif

        @if(count($organizations) > 1)
            <div class="ty-card">
                <div class="ty-bar-group">
                    <span class="ty-bar-label">Organisasi:</span>
                    @foreach($organizations as $org)
                        <x-filament::button
                            size="sm"
                            :color="$organization === $org['id'] ? 'primary' : 'gray'"
                            wire:click="selectOrganization('{{ $org['id'] }}')"
                        >
                            {{ $org['name'] }}
                        </x-filament::button>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="ty-card">
            <div class="ty-bar">
                <div>
                    <h3 class="ty-h3" style="margin: 0;">Mode Cepat Dapur Pusat</h3>
                    <p class="ty-muted" style="margin: 0.15rem 0 0;">Untuk pekerjaan harian tanpa bolak-balik tab, gunakan <strong>+ Belanja Cepat (1 Klik)</strong> atau <strong>+ Masak Cepat (1 Klik)</strong> di kanan atas. Tab langkah di bawah tetap tersedia untuk kontrol detail / QC bertahap.</p>
                </div>
            </div>
        </div>

        <div class="ty-erp-steps" role="tablist" aria-label="Langkah alur produksi ERP">
            @foreach($steps as $step)
                <button
                    type="button"
                    wire:click="selectSection('{{ $step['key'] }}')"
                    class="ty-erp-step {{ $section === $step['key'] ? 'is-active' : '' }}"
                >
                    <div class="ty-erp-step__head">
                        <span class="ty-erp-step__num">{{ $step['num'] }}</span>
                        <span class="ty-erp-step__title">{{ $step['title'] }}</span>
                    </div>
                    <p class="ty-erp-step__desc">{{ $step['desc'] }}</p>
                </button>
            @endforeach
        </div>

        <div class="ty-card">
            <div class="ty-bar">
                <div class="ty-bar-group">
                    <span class="ty-bar-label">Pemantauan:</span>
                    @foreach($monitors as $mKey => $mLabel)
                        <x-filament::button
                            size="xs"
                            :color="$section === $mKey ? 'primary' : 'gray'"
                            wire:click="selectSection('{{ $mKey }}')"
                        >
                            {{ $mLabel }}
                        </x-filament::button>
                    @endforeach
                </div>

                @if(! empty($erpContext['filter_stores']))
                    <div class="ty-bar-group">
                        <span class="ty-bar-label">Gudang:</span>
                        <select wire:change="selectStore($event.target.value)" class="ty-select">
                            @if($erpContext['can_manage'] ?? false)
                                <option value="">Semua Gudang</option>
                            @endif
                            @foreach($erpContext['filter_stores'] as $sId => $sName)
                                <option value="{{ $sId }}" @selected($store_id === $sId)>{{ $sName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </div>
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
