<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Services\SettingsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/** @property Schema $form */
class ManageSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $title = 'Settings';

    protected string $view = 'filament.pages.manage-settings';

    public ?array $data = [];

    /** Secrets live here. Owner only. */
    public static function canAccess(): bool
    {
        return Auth::user()?->isSuperAdmin() ?? false;
    }

    public function mount(SettingsService $settings): void
    {
        $this->form->fill([
            'business_name' => $settings->get('business.name', 'Datari'),
            'business_ussd' => $settings->get('business.ussd', '*415*13*1226#'),
            'business_whatsapp' => $settings->get('business.whatsapp', '+233537054673'),
            'whatsapp_enabled' => (bool) $settings->get('whatsapp.enabled', false),
            'whatsapp_phone_number_id' => $settings->get('whatsapp.phone_number_id'),
            'ai_model' => $settings->get('ai.model', 'claude-sonnet-4-6'),
            'n8n_webhook' => $settings->get('social.n8n_webhook'),
            'delivery_driver' => $settings->get('delivery.driver', 'mock'),
            ...$this->providerState($settings, 'delivery', 'delivery'),
            ...$this->providerState($settings, 'delivery.secondary', 'delivery_secondary'),
            'delivery_poll_initial_seconds' => (int) ($settings->get('delivery.poll_initial_seconds') ?? 30),
            'delivery_poll_max_seconds' => (int) ($settings->get('delivery.poll_max_seconds') ?? 300),
            'delivery_poll_timeout_minutes' => (int) ($settings->get('delivery.poll_timeout_minutes') ?? 90),
            'sms_sender_id' => $settings->get('sms.sender_id', 'Datari'),
            'orders_enabled' => (bool) $settings->get('orders.enabled', true),
            'orders_daily_cap' => (int) $settings->get('orders.daily_cap', 0),
            'alerts_phone' => $settings->get('alerts.phone'),
            'delivery_mock_outcome' => $settings->get('delivery.mock_outcome', 'success'),
            'ussd_enabled' => (bool) $settings->get('ussd.enabled', true),
            'ussd_gateway' => $settings->get('ussd.gateway', 'auto'),
            'ussd_payment_mode' => $settings->get('ussd.payment_mode', 'sms_link'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()->tabs([
                    Tabs\Tab::make('Business')->schema([
                        TextInput::make('business_name')->required(),
                        TextInput::make('business_ussd')->label('USSD code')->required(),
                        TextInput::make('business_whatsapp')->label('WhatsApp number')->required(),
                    ]),

                    Tabs\Tab::make('WhatsApp')->schema([
                        Toggle::make('whatsapp_enabled'),
                        TextInput::make('whatsapp_phone_number_id')->label('Phone number ID'),
                        /* Secrets are write-only. They are never rendered back into the form,
                           because a settings page that echoes tokens is a token leak waiting
                           for one screen share. */
                        TextInput::make('whatsapp_access_token')
                            ->label('Access token')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Stored encrypted. Leave blank to keep the current token.'),
                        TextInput::make('whatsapp_verify_token')
                            ->password()
                            ->dehydrated(fn (?string $state): bool => filled($state)),
                    ]),

                    Tabs\Tab::make('AI')->schema([
                        TextInput::make('ai_model')->default('claude-sonnet-4-6'),
                        TextInput::make('ai_api_key')
                            ->label('Anthropic API key')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Stored encrypted. Leave blank to keep the current key.'),
                    ]),

                    Tabs\Tab::make('Payments')->schema([
                        TextInput::make('paystack_secret')
                            ->label('Paystack secret key')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Stored encrypted.'),
                    ]),

                    /* The tab that decides whether real bundles reach real phones.
                       It is a form rather than code because reseller APIs get switched,
                       and switching one should not need a deploy. */
                    Tabs\Tab::make('Delivery')->schema([
                        Select::make('delivery_driver')
                            ->label('Provider')
                            ->options([
                                'mock' => 'Mock (nothing is actually sent)',
                                'http' => 'HTTP reseller API',
                                'failover' => 'HTTP reseller API with failover',
                            ])
                            ->live()
                            ->required()
                            ->helperText('Leave on Mock until the endpoint below is tested. Failover tries the secondary provider when the primary cannot deliver.'),

                        Section::make('Primary provider')
                            ->schema($this->providerFields('delivery', false))
                            ->visible(fn ($get): bool => in_array($get('delivery_driver'), ['http', 'failover'], true)),

                        Section::make('Secondary provider (failover)')
                            ->description('Only used when the driver above is set to failover.')
                            ->schema($this->providerFields('delivery_secondary', true))
                            ->visible(fn ($get): bool => $get('delivery_driver') === 'failover'),

                        Section::make('Async delivery polling')
                            ->description('How often a processing delivery is checked again, and when polling gives up.')
                            ->schema([
                                TextInput::make('delivery_poll_initial_seconds')
                                    ->label('First status check after (seconds)')
                                    ->numeric()
                                    ->minValue(1)
                                    ->default(30),
                                TextInput::make('delivery_poll_max_seconds')
                                    ->label('Maximum gap between status checks (seconds)')
                                    ->numeric()
                                    ->minValue(1)
                                    ->default(300),
                                TextInput::make('delivery_poll_timeout_minutes')
                                    ->label('Stop polling after (minutes)')
                                    ->numeric()
                                    ->minValue(1)
                                    ->default(90),
                            ]),
                    ]),

                    Tabs\Tab::make('SMS')->schema([
                        TextInput::make('sms_sender_id')
                            ->label('Sender ID')
                            ->default('Datari')
                            ->maxLength(11)
                            ->helperText('Must be registered with Arkesel. Max 11 characters.'),
                        TextInput::make('sms_api_key')
                            ->label('Arkesel API key')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Stored encrypted. Delivery and refund messages go out over SMS.'),
                    ]),

                    /* The two levers that bound risk during launch. Both take effect
                       immediately across portal, WhatsApp and USSD. */
                    Tabs\Tab::make('Orders')->schema([
                        Toggle::make('orders_enabled')
                            ->label('Accept new orders')
                            ->helperText('Turn off to halt all new orders instantly. Existing orders still deliver.'),
                        TextInput::make('orders_daily_cap')
                            ->label('Daily order cap')
                            ->numeric()
                            ->minValue(0)
                            ->helperText('0 means no cap. Counts paid/processing/delivered orders paid today (money at risk); pending, failed and refunded orders do not count. During soft launch, set a low number so a bug cannot drain your float.'),
                        TextInput::make('alerts_phone')
                            ->label('Alert phone number')
                            ->tel()
                            ->helperText('Low-float and other operational alerts are texted here.'),
                        Select::make('delivery_mock_outcome')
                            ->label('Mock outcome (drills only)')
                            ->options([
                                'success' => 'Success',
                                'fail_permanent' => 'Permanent failure (auto-refund)',
                                'fail_transient' => 'Transient failure (retry then refund)',
                                'soft_fail' => 'Soft failure (provider says no)',
                                'processing_then_success' => 'Processing, then success (async drill)',
                                'processing_forever' => 'Processing forever (poll timeout drill)',
                            ])
                            ->helperText('Only used when the delivery driver is Mock. Lets you rehearse failures safely.'),
                    ]),

                    Tabs\Tab::make('USSD')->schema([
                        Toggle::make('ussd_enabled')
                            ->label('Enable USSD ordering')
                            ->helperText('Turn off to show a temporary maintenance message on *415*13*1226#.'),
                        Select::make('ussd_gateway')
                            ->label('Aggregator protocol')
                            ->options([
                                'auto' => 'Auto-detect (recommended)',
                                'arkesel' => 'Arkesel',
                                'nalo' => 'Nalo Solutions',
                                'hubtel' => 'Hubtel',
                                'africastalking' => "Africa's Talking",
                            ])
                            ->default('auto')
                            ->helperText('Callback URL: /webhooks/ussd'),
                        Select::make('ussd_payment_mode')
                            ->label('Payment completion mode')
                            ->options([
                                'sms_link' => 'SMS checkout link (safest default)',
                                'momo_prompt' => 'Direct Mobile Money PIN prompt (falls back to SMS)',
                            ])
                            ->default('sms_link'),
                        TextInput::make('ussd_webhook_secret')
                            ->label('Webhook secret token (optional)')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Stored encrypted. Send via X-USSD-Secret header, Bearer token, or ?token=. Leave blank to keep current value.'),
                    ]),

                    Tabs\Tab::make('Automation')->schema([
                        TextInput::make('n8n_webhook')->label('n8n webhook URL')->url(),
                    ]),
                ]),
            ])
            ->statePath('data');
    }

    public function save(SettingsService $settings): void
    {
        $state = $this->form->getState();

        $settings->set('business.name', $state['business_name']);
        $settings->set('business.ussd', $state['business_ussd']);
        $settings->set('business.whatsapp', $state['business_whatsapp']);
        $settings->set('whatsapp.enabled', (bool) ($state['whatsapp_enabled'] ?? false), 'whatsapp');
        $settings->set('whatsapp.phone_number_id', $state['whatsapp_phone_number_id'] ?? null, 'whatsapp');
        $settings->set('ai.model', $state['ai_model'] ?? 'claude-sonnet-4-6', 'ai');
        $settings->set('social.n8n_webhook', $state['n8n_webhook'] ?? null, 'social');

        $settings->set('delivery.driver', $state['delivery_driver'] ?? 'mock', 'delivery');
        $this->saveProviderSettings($settings, $state, 'delivery', 'delivery');
        $this->saveProviderSettings($settings, $state, 'delivery.secondary', 'delivery_secondary');
        $settings->set('delivery.poll_initial_seconds', (int) ($state['delivery_poll_initial_seconds'] ?? 30), 'delivery');
        $settings->set('delivery.poll_max_seconds', (int) ($state['delivery_poll_max_seconds'] ?? 300), 'delivery');
        $settings->set('delivery.poll_timeout_minutes', (int) ($state['delivery_poll_timeout_minutes'] ?? 90), 'delivery');

        $settings->set('sms.sender_id', $state['sms_sender_id'] ?? 'Datari', 'sms');
        $settings->set('orders.enabled', (bool) ($state['orders_enabled'] ?? true), 'orders');
        $settings->set('orders.daily_cap', (int) ($state['orders_daily_cap'] ?? 0), 'orders');
        $settings->set('alerts.phone', $state['alerts_phone'] ?? null, 'alerts');
        $settings->set('delivery.mock_outcome', $state['delivery_mock_outcome'] ?? 'success', 'delivery');
        $settings->set('ussd.enabled', (bool) ($state['ussd_enabled'] ?? true), 'ussd');
        $settings->set('ussd.gateway', $state['ussd_gateway'] ?? 'auto', 'ussd');
        $settings->set('ussd.payment_mode', $state['ussd_payment_mode'] ?? 'sms_link', 'ussd');

        foreach ([
            'whatsapp_access_token' => ['whatsapp.access_token', 'whatsapp'],
            'whatsapp_verify_token' => ['whatsapp.verify_token', 'whatsapp'],
            'ai_api_key' => ['ai.api_key', 'ai'],
            'paystack_secret' => ['payments.paystack_secret', 'payments'],
            'delivery_auth_token' => ['delivery.auth_token', 'delivery'],
            'delivery_webhook_secret' => ['delivery.webhook_secret', 'delivery'],
            'delivery_secondary_auth_token' => ['delivery.secondary.auth_token', 'delivery'],
            'delivery_secondary_webhook_secret' => ['delivery.secondary.webhook_secret', 'delivery'],
            'sms_api_key' => ['sms.api_key', 'sms'],
            'ussd_webhook_secret' => ['ussd.webhook_secret', 'ussd'],
        ] as $field => [$key, $group]) {
            if (filled($state[$field] ?? null)) {
                $settings->set($key, $state[$field], $group, encrypted: true);
            }
        }

        Notification::make()->title('Settings saved')->success()->send();
    }

    /**
     * Non-secret provider settings, keyed by suffix. The same set exists under
     * delivery.* for the primary and delivery.secondary.* for the failover.
     * Secrets (auth_token, webhook_secret) are deliberately absent: they are
     * write-only and saved separately, encrypted.
     *
     * @return array<string, mixed>
     */
    private function providerDefaults(): array
    {
        return [
            'provider_name' => null,
            'endpoint' => null,
            'auth_type' => 'bearer',
            'auth_header' => 'X-API-Key',
            'field_msisdn' => 'recipient',
            'field_bundle' => 'plan',
            'field_network' => null,
            'network_map' => null,
            'send_amount' => true,
            'field_amount' => 'amount',
            'amount_source' => 'selling',
            'amount_unit' => 'pesewas',
            'field_reference' => 'reference',
            'number_format' => 'local',
            'success_path' => 'status',
            'success_value' => 'success',
            'status_path' => 'status',
            'delivered_values' => 'delivered,completed,complete,success,successful,sent,done',
            'processing_values' => 'processing,pending,accepted,queued,in_progress,inprogress',
            'failed_values' => 'failed,failure,refunded,rejected,error,declined,cancelled,canceled',
            'reference_path' => 'reference',
            'status_endpoint' => null,
            'status_reference_param' => 'reference',
            'webhook_signature_header' => 'X-Signature',
            'webhook_reference_path' => 'reference',
            'webhook_provider_reference_path' => 'data.reference',
            'webhook_status_path' => null,
            'balance_endpoint' => null,
            'balance_path' => 'balance',
            'balance_unit' => 'cedis',
            'balance_threshold_pesewas' => 5000_00,
        ];
    }

    /** @return array<string, mixed> form state for one provider */
    private function providerState(SettingsService $settings, string $settingsPrefix, string $statePrefix): array
    {
        $state = [];

        foreach ($this->providerDefaults() as $suffix => $default) {
            $value = $settings->get("{$settingsPrefix}.{$suffix}") ?? $default;

            $state["{$statePrefix}_{$suffix}"] = match ($suffix) {
                'send_amount' => (bool) $value,
                'balance_threshold_pesewas' => (int) $value,
                default => $value,
            };
        }

        return $state;
    }

    /**
     * Writes one provider's settings. Fields hidden by the current driver are
     * absent from the form state, and skipping absent keys means switching the
     * driver to Mock (or away from failover) never wipes a configured provider.
     *
     * @param  array<string, mixed>  $state
     */
    private function saveProviderSettings(SettingsService $settings, array $state, string $settingsPrefix, string $statePrefix): void
    {
        foreach (array_keys($this->providerDefaults()) as $suffix) {
            $field = "{$statePrefix}_{$suffix}";

            if (! array_key_exists($field, $state)) {
                continue;
            }

            $value = match ($suffix) {
                'send_amount' => (bool) $state[$field],
                'balance_threshold_pesewas' => (int) $state[$field],
                default => $state[$field],
            };

            $settings->set("{$settingsPrefix}.{$suffix}", $value, 'delivery');
        }
    }

    /**
     * The field set shared by the primary and secondary providers. Primary
     * fields show for the http and failover drivers; secondary fields only
     * for failover.
     *
     * @return array<int, mixed>
     */
    private function providerFields(string $statePrefix, bool $secondary): array
    {
        $visible = fn ($get): bool => $secondary
            ? $get('delivery_driver') === 'failover'
            : in_array($get('delivery_driver'), ['http', 'failover'], true);

        $field = fn (string $suffix): string => "{$statePrefix}_{$suffix}";

        return [
            TextInput::make($field('provider_name'))
                ->label('Provider name')
                ->placeholder($secondary ? 'e.g. HashCommerceGH' : 'e.g. DataHub Ghana')
                ->helperText('Used to name this provider in low-float alerts.')
                ->visible($visible),

            TextInput::make($field('endpoint'))
                ->label('Endpoint URL')
                ->url()
                ->visible($visible),

            Select::make($field('auth_type'))
                ->label('Auth')
                ->options(['bearer' => 'Bearer token', 'api_key' => 'API key header', 'none' => 'None'])
                ->default('bearer')
                ->live()
                ->visible($visible),

            TextInput::make($field('auth_header'))
                ->label('API key header name')
                ->placeholder('X-API-Key')
                ->visible(fn ($get): bool => $visible($get) && $get($field('auth_type')) === 'api_key'),

            TextInput::make($field('auth_token'))
                ->label('Token or key')
                ->password()
                ->revealable()
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->helperText('Stored encrypted. Leave blank to keep the current one.')
                ->visible($visible),

            TextInput::make($field('field_msisdn'))->label('Field: number')->default('recipient')->visible($visible),
            TextInput::make($field('field_bundle'))->label('Field: bundle code')->default('plan')->visible($visible),

            TextInput::make($field('field_network'))
                ->label('Field: network')
                ->placeholder('networkKey')
                ->helperText('Leave blank to omit the network from the request.')
                ->visible($visible),

            Textarea::make($field('network_map'))
                ->label('Network map (JSON)')
                ->placeholder('{"mtn":"YELLO","telecel":"TELECEL","airteltigo":"AT_PREMIUM"}')
                ->helperText('Maps our network codes (mtn, telecel, airteltigo) to the values this provider expects. A per-bundle provider network on the Cost prices page overrides this.')
                ->rows(2)
                ->rules(['nullable', 'json'])
                ->visible($visible),

            Toggle::make($field('send_amount'))
                ->label('Send amount field')
                ->default(true)
                ->helperText('Turn off if this provider rejects an amount in the request.')
                ->visible($visible),

            TextInput::make($field('field_amount'))->label('Field: amount')->default('amount')->visible($visible),

            Select::make($field('amount_source'))
                ->label('Amount to send')
                ->options(['selling' => 'Selling price', 'cost' => 'Cost price'])
                ->default('selling')
                ->visible($visible),

            Select::make($field('amount_unit'))
                ->label('Amount unit the provider wants')
                ->options(['pesewas' => 'Pesewas (550)', 'cedis' => 'Cedis (5.50)'])
                ->default('pesewas')
                ->visible($visible),

            TextInput::make($field('field_reference'))->label('Field: reference')->default('reference')->visible($visible),

            Select::make($field('number_format'))
                ->label('Number format the provider wants')
                ->options(['local' => '0244123456', 'e164' => '+233244123456'])
                ->default('local')
                ->visible($visible),

            TextInput::make($field('success_path'))->label('Success field path')->default('status')->visible($visible),
            TextInput::make($field('success_value'))->label('Success value')->default('success')->visible($visible),
            TextInput::make($field('status_path'))
                ->label('Status field path')
                ->default('status')
                ->helperText('Where the delivery status lives in status and webhook responses.')
                ->visible($visible),

            TextInput::make($field('delivered_values'))
                ->label('Delivered status values')
                ->default('delivered,completed,complete,success,successful,sent,done')
                ->helperText('Comma-separated status values that mean the bundle arrived.')
                ->visible($visible),

            TextInput::make($field('processing_values'))
                ->label('Processing status values')
                ->default('processing,pending,accepted,queued,in_progress,inprogress')
                ->helperText('Comma-separated status values that mean keep polling.')
                ->visible($visible),

            TextInput::make($field('failed_values'))
                ->label('Failed status values')
                ->default('failed,failure,refunded,rejected,error,declined,cancelled,canceled')
                ->helperText('Comma-separated status values that mean the delivery failed.')
                ->visible($visible),

            TextInput::make($field('reference_path'))->label('Provider reference path')->default('reference')->visible($visible),

            TextInput::make($field('status_endpoint'))
                ->label('Status endpoint URL')
                ->placeholder('https://provider.example/status/{reference}')
                ->helperText('May contain {reference} or {order_reference} placeholders. Without one, the reference is sent as the query parameter below.')
                ->visible($visible),

            TextInput::make($field('status_reference_param'))
                ->label('Status reference query parameter')
                ->default('reference')
                ->visible($visible),

            TextInput::make($field('webhook_secret'))
                ->label('Webhook secret')
                ->password()
                ->revealable()
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->helperText('Stored encrypted. Leave blank to keep the current one.')
                ->visible($visible),

            TextInput::make($field('webhook_signature_header'))
                ->label('Webhook signature header')
                ->placeholder('X-Signature')
                ->visible($visible),

            TextInput::make($field('webhook_reference_path'))
                ->label('Webhook: our reference path')
                ->default('reference')
                ->helperText('Dot path to our order reference in webhook payloads.')
                ->visible($visible),

            TextInput::make($field('webhook_provider_reference_path'))
                ->label('Webhook: provider reference path')
                ->default('data.reference')
                ->visible($visible),

            TextInput::make($field('webhook_status_path'))
                ->label('Webhook: status path')
                ->helperText('Leave blank to reuse the status field path above.')
                ->visible($visible),

            TextInput::make($field('balance_endpoint'))
                ->label('Balance endpoint URL')
                ->url()
                ->helperText('Leave blank to skip low-float checks for this provider.')
                ->visible($visible),

            TextInput::make($field('balance_path'))
                ->label('Balance field path')
                ->default('balance')
                ->helperText('Dot path to the number in the balance response, e.g. data.balance.')
                ->visible($visible),

            Select::make($field('balance_unit'))
                ->label('Balance unit the provider reports')
                ->options(['pesewas' => 'Pesewas (550)', 'cedis' => 'Cedis (5.50)'])
                ->default('cedis')
                ->visible($visible),

            TextInput::make($field('balance_threshold_pesewas'))
                ->label('Low-float alert threshold (pesewas)')
                ->numeric()
                ->minValue(0)
                ->default(5000_00)
                ->helperText('500000 pesewas is GHS 5,000. An alert is sent below this float.')
                ->visible($visible),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('save')->label('Save')->action('save')];
    }
}
