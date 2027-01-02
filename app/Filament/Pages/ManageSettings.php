<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Services\SettingsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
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
            'delivery_endpoint' => $settings->get('delivery.endpoint'),
            'delivery_auth_type' => $settings->get('delivery.auth_type', 'bearer'),
            'delivery_auth_header' => $settings->get('delivery.auth_header', 'X-API-Key'),
            'delivery_field_msisdn' => $settings->get('delivery.field_msisdn', 'recipient'),
            'delivery_field_bundle' => $settings->get('delivery.field_bundle', 'plan'),
            'delivery_field_amount' => $settings->get('delivery.field_amount', 'amount'),
            'delivery_field_reference' => $settings->get('delivery.field_reference', 'reference'),
            'delivery_number_format' => $settings->get('delivery.number_format', 'local'),
            'delivery_amount_unit' => $settings->get('delivery.amount_unit', 'pesewas'),
            'delivery_success_path' => $settings->get('delivery.success_path', 'status'),
            'delivery_success_value' => $settings->get('delivery.success_value', 'success'),
            'delivery_reference_path' => $settings->get('delivery.reference_path', 'reference'),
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
                            ])
                            ->live()
                            ->required()
                            ->helperText('Leave on Mock until the endpoint below is tested.'),

                        TextInput::make('delivery_endpoint')
                            ->label('Endpoint URL')
                            ->url()
                            ->visible(fn ($get): bool => $get('delivery_driver') === 'http'),

                        Select::make('delivery_auth_type')
                            ->label('Auth')
                            ->options(['bearer' => 'Bearer token', 'api_key' => 'API key header', 'none' => 'None'])
                            ->default('bearer')
                            ->visible(fn ($get): bool => $get('delivery_driver') === 'http'),

                        TextInput::make('delivery_auth_header')
                            ->label('API key header name')
                            ->placeholder('X-API-Key')
                            ->visible(fn ($get): bool => $get('delivery_auth_type') === 'api_key'),

                        TextInput::make('delivery_auth_token')
                            ->label('Token or key')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Stored encrypted. Leave blank to keep the current one.')
                            ->visible(fn ($get): bool => $get('delivery_driver') === 'http'),

                        TextInput::make('delivery_field_msisdn')->label('Field: number')->default('recipient'),
                        TextInput::make('delivery_field_bundle')->label('Field: bundle code')->default('plan'),
                        TextInput::make('delivery_field_amount')->label('Field: amount')->default('amount'),
                        TextInput::make('delivery_field_reference')->label('Field: reference')->default('reference'),

                        Select::make('delivery_number_format')
                            ->label('Number format the provider wants')
                            ->options(['local' => '0244123456', 'e164' => '+233244123456'])
                            ->default('local'),

                        Select::make('delivery_amount_unit')
                            ->label('Amount unit the provider wants')
                            ->options(['pesewas' => 'Pesewas (550)', 'cedis' => 'Cedis (5.50)'])
                            ->default('pesewas'),

                        TextInput::make('delivery_success_path')->label('Success field path')->default('status'),
                        TextInput::make('delivery_success_value')->label('Success value')->default('success'),
                        TextInput::make('delivery_reference_path')->label('Provider reference path')->default('reference'),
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
                            ->helperText('0 means no cap. During soft launch, set a low number so a bug cannot drain your float.'),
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

        foreach ([
            'delivery.driver' => 'delivery_driver',
            'delivery.endpoint' => 'delivery_endpoint',
            'delivery.auth_type' => 'delivery_auth_type',
            'delivery.auth_header' => 'delivery_auth_header',
            'delivery.field_msisdn' => 'delivery_field_msisdn',
            'delivery.field_bundle' => 'delivery_field_bundle',
            'delivery.field_amount' => 'delivery_field_amount',
            'delivery.field_reference' => 'delivery_field_reference',
            'delivery.number_format' => 'delivery_number_format',
            'delivery.amount_unit' => 'delivery_amount_unit',
            'delivery.success_path' => 'delivery_success_path',
            'delivery.success_value' => 'delivery_success_value',
            'delivery.reference_path' => 'delivery_reference_path',
        ] as $key => $field) {
            $settings->set($key, $state[$field] ?? null, 'delivery');
        }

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
            'sms_api_key' => ['sms.api_key', 'sms'],
            'ussd_webhook_secret' => ['ussd.webhook_secret', 'ussd'],
        ] as $field => [$key, $group]) {
            if (filled($state[$field] ?? null)) {
                $settings->set($key, $state[$field], $group, encrypted: true);
            }
        }

        Notification::make()->title('Settings saved')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('save')->label('Save')->action('save')];
    }
}
