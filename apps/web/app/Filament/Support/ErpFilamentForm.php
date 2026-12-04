<?php

namespace App\Filament\Support;

use App\Modules\Identity\Infrastructure\Backend;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

final class ErpFilamentForm
{
    public static function schema(array $form): array
    {
        $fields = $form['fields'] ?? [];
        $keys = array_column($fields, 'key');
        $hasPairedPurchase = in_array('quantities', $keys, true) && in_array('amounts', $keys, true);
        $components = [];

        foreach ($fields as $field) {
            $key = (string) $field['key'];
            $label = (string) $field['label'];
            $kind = (string) $field['kind'];
            $options = is_array($field['options'] ?? null) ? $field['options'] : [];
            $optional = (bool) ($field['optional'] ?? false);

            if ($hasPairedPurchase && $key === 'quantities') {
                $components[] = Repeater::make('__purchase_lines')
                    ->label('Daftar Bahan Pembelian')
                    ->schema([
                        Select::make('item_id')
                            ->label('Bahan / Kemasan')
                            ->options($options)
                            ->searchable()
                            ->required(),
                        TextInput::make('quantity')
                            ->label('Jumlah')
                            ->required(),
                        TextInput::make('amount')
                            ->label('Total Harga (Rp)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->prefix('Rp')
                            ->required(),
                    ])
                    ->columns(3)
                    ->minItems(1)
                    ->defaultItems(1)
                    ->columnSpanFull()
                    ->addActionLabel('+ Tambah Baris Bahan');

                continue;
            }

            if ($hasPairedPurchase && $key === 'amounts') {
                continue;
            }

            if (in_array($kind, ['quantity_map', 'money_map'], true)) {
                $valueInput = TextInput::make('value')
                    ->label($kind === 'money_map' ? 'Nominal (Rp)' : 'Jumlah')
                    ->required();
                if ($kind === 'money_map') {
                    $valueInput = $valueInput->numeric()->integer()->minValue(0)->prefix('Rp');
                }
                $components[] = Repeater::make($key)
                    ->label($label)
                    ->schema([
                        Select::make('item_id')
                            ->label('Item / Lot / Akun')
                            ->options($options)
                            ->searchable()
                            ->required(),
                        $valueInput,
                    ])
                    ->columns(2)
                    ->minItems($optional ? 0 : 1)
                    ->defaultItems($optional ? 0 : 1)
                    ->columnSpanFull()
                    ->addActionLabel('+ Tambah Baris');

                continue;
            }

            if ($kind === 'choice') {
                $components[] = Select::make($key)
                    ->label($label)
                    ->options($options)
                    ->searchable()
                    ->required(! $optional);

                continue;
            }

            if ($kind === 'date') {
                $components[] = DatePicker::make($key)
                    ->label($label)
                    ->native(true)
                    ->format('Y-m-d')
                    ->displayFormat('Y-m-d')
                    ->required(! $optional);

                continue;
            }

            if ($kind === 'integer') {
                $components[] = TextInput::make($key)
                    ->label($label)
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->required(! $optional);

                continue;
            }

            if ($kind === 'consent') {
                $components[] = Checkbox::make($key)
                    ->label($label)
                    ->accepted()
                    ->columnSpanFull()
                    ->required();

                continue;
            }

            $components[] = TextInput::make($key)
                ->label($label)
                ->required(! $optional);
        }

        if (count($components) >= 2) {
            return [
                Grid::make(['default' => 1, 'sm' => 2])->schema($components),
            ];
        }

        return $components;
    }

    public static function buildBody(array $form, array $data): array
    {
        $fields = $form['fields'] ?? [];
        $keys = array_column($fields, 'key');
        $hasPairedPurchase = in_array('quantities', $keys, true) && in_array('amounts', $keys, true);
        $body = is_array($form['fixed'] ?? null) ? $form['fixed'] : [];

        if ($hasPairedPurchase) {
            $quantities = [];
            $amounts = [];
            foreach ($data['__purchase_lines'] ?? [] as $line) {
                $id = (string) ($line['item_id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $quantities[$id] = (string) ($line['quantity'] ?? '');
                $amounts[$id] = (int) ($line['amount'] ?? 0);
            }
            $body['quantities'] = $quantities;
            $body['amounts'] = $amounts;
        }

        foreach ($fields as $field) {
            $key = (string) $field['key'];
            $kind = (string) $field['kind'];
            if ($hasPairedPurchase && in_array($key, ['quantities', 'amounts'], true)) {
                continue;
            }
            $val = $data[$key] ?? null;
            if (in_array($kind, ['quantity_map', 'money_map'], true)) {
                $map = [];
                foreach (is_array($val) ? $val : [] as $row) {
                    $id = (string) ($row['item_id'] ?? '');
                    if ($id === '' || ($row['value'] ?? '') === '' || $row['value'] === null) {
                        continue;
                    }
                    $map[$id] = $kind === 'money_map' ? (int) $row['value'] : (string) $row['value'];
                }
                $body[$key] = $map;
            } elseif ($kind === 'integer') {
                $body[$key] = ($val === null || $val === '') ? null : (int) $val;
            } elseif ($kind === 'consent') {
                $body[$key] = (bool) $val;
            } else {
                $body[$key] = $val;
            }
        }

        $body['operation_id'] = (string) Str::uuid();

        return $body;
    }

    public static function submit(string $org, array $form, array $data): bool
    {
        if (session()->has('erp_pending.'.$org)) {
            Notification::make()
                ->title('Ada permintaan yang hasilnya belum pasti')
                ->body('Selesaikan atau ulangi permintaan sebelumnya terlebih dahulu.')
                ->warning()
                ->send();

            return false;
        }

        $body = self::buildBody($form, $data);
        $pending = [
            'path' => 'organizations/'.$org.'/erp/'.$form['operation'],
            'body' => $body,
            'form' => $form,
            'display' => [],
            'snapshot' => '',
            'organization' => $org,
            'actor' => session('api_user.id'),
            'target' => '/erp?organization='.$org,
        ];

        return self::dispatch($org, $pending);
    }

    public static function retryPending(string $org): bool
    {
        $pending = session('erp_pending.'.$org);
        if (! is_array($pending) || ($pending['organization'] ?? null) !== $org || ($pending['actor'] ?? null) !== session('api_user.id')) {
            return false;
        }

        return self::dispatch($org, $pending);
    }

    private static function dispatch(string $org, array $p): bool
    {
        $key = 'erp_pending.'.$org;
        $form = $p['form'] ?? [];
        try {
            $res = app(Backend::class)->raw('POST', $p['path'], $p['body']);
        } catch (ConnectionException) {
            session()->put($key, $p);
            Notification::make()
                ->title('Koneksi terputus (Hasil belum pasti)')
                ->body('Jangan buat input pengganti. Klik "Ulangi Permintaan yang Sama" untuk memastikan status.')
                ->warning()
                ->send();

            return false;
        }

        $status = $res->status();
        if ($status === 401) {
            session()->invalidate();
            session()->regenerateToken();

            return false;
        }

        if ($status >= 200 && $status < 300) {
            $d = $res->json('data');
            $validAck = is_array($d)
                && ($d['organization_id'] ?? null) === $org
                && is_string($d['id'] ?? null)
                && is_int($d['version'] ?? null)
                && ($d['operation_id'] ?? null) === ($p['body']['operation_id'] ?? null)
                && (empty($form['expected_id']) || $d['id'] === $form['expected_id'])
                && (empty($form['expected_version']) || $d['version'] === $form['expected_version']);

            if ($validAck) {
                session()->forget($key);
                Notification::make()
                    ->title(($form['label'] ?? 'Tindakan ERP').' berhasil disimpan')
                    ->success()
                    ->send();

                return true;
            }

            session()->put($key, $p);
            Notification::make()
                ->title('Respons server tidak lengkap')
                ->body('Permintaan dibekukan. Gunakan tombol Ulangi Permintaan yang Sama.')
                ->warning()
                ->send();

            return false;
        }

        if ($status >= 500 || in_array($status, [408, 429], true) || session()->has($key)) {
            session()->put($key, $p);
            Notification::make()
                ->title('Hasil permintaan belum pasti (HTTP '.$status.')')
                ->body('Permintaan tetap dibekukan dengan UUID yang sama. Klik Ulangi Permintaan.')
                ->warning()
                ->send();

            return false;
        }

        $msg = $res->json('message') ?: collect($res->json('errors') ?? [])->flatten()->first() ?: 'Permintaan ditolak oleh server.';
        Notification::make()
            ->title('Gagal menyimpan')
            ->body((string) $msg)
            ->danger()
            ->send();

        return false;
    }
}
