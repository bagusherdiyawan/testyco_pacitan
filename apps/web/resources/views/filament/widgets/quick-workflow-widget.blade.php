<x-filament-widgets::widget>
    <div class="ty-stack">
        <div class="ty-card">
            <div class="ty-bar" style="margin-bottom: 0.75rem;">
                <div>
                    <h3 class="ty-h3" style="margin: 0;">Alur Kerja Harian TestyCo</h3>
                    <p class="ty-muted" style="margin: 0.15rem 0 0;">Klik langsung langkah yang ingin dikerjakan — cocok untuk operasional harian maupun staf multi-jabatan.</p>
                </div>
            </div>

            <div class="ty-erp-steps" style="margin-bottom: 1rem;">
                @foreach($this->getSteps() as $step)
                    <a href="{{ $step['url'] }}" class="ty-erp-step" style="text-decoration: none; color: inherit;">
                        <div class="ty-erp-step__head">
                            <span class="ty-erp-step__num">{{ $step['num'] }}</span>
                            <span class="ty-erp-step__title">{{ $step['title'] }}</span>
                        </div>
                        <p class="ty-erp-step__desc">{{ $step['desc'] }}</p>
                    </a>
                @endforeach
            </div>

            <div class="ty-bar-group" style="flex-wrap: wrap; gap: 0.5rem;">
                <span class="ty-bar-label">Pintasan Cepat:</span>
                @foreach($this->getQuickLinks() as $link)
                    <x-filament::button
                        tag="a"
                        size="sm"
                        :color="$link['tone']"
                        :href="$link['url']"
                        :title="$link['hint']"
                    >
                        {{ $link['label'] }}
                    </x-filament::button>
                @endforeach
            </div>
        </div>
    </div>
</x-filament-widgets::widget>
