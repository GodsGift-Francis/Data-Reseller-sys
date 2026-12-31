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
            'business_delivery_notice' => $settings->get('business.delivery_notice', ''),
            'business_ussd' => $settings->get('business.ussd', '*415*13*1226#'),
            'business_whatsapp' => $settings->get('business.whatsapp', '+233537054673'),
            'whatsapp_enabled' => (bool) $settings->get('whatsapp.enabled', false),
            'whatsapp_phone_number_id' => $settings->get('whatsapp.phone_number_id'),
            'ai_model' => $settings->get('ai.model', 'claude-sonnet-4-6'),
            'n8n_webhook' => $settings->get('social.n8n_webhook'),
            'delivery_driver' => $settings->get('delivery.driver', 'mock'),
            'korba_environment' => $settings->get('korba.environment', config('korba.environment', 'sandbox')),
            'korba_client_id' => $settings->get('korba.client_id', config('korba.client_id')),
            'korba_callback_url' => $settings->get('korba.callback_url', config('korba.callback_url')) ?: route('webhooks.korba', [], true),
            'datasitebuilder_environment' => $settings->get('datasitebuilder.environment', 'test'),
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
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()->tabs([
                    Tabs\Tab::make('Business')->schema([
                        TextInput::make('business_name')->required(),
                        TextInput::make('business_delivery_notice')->label('Customer delivery notice')->maxLength(240)
                            ->helperText('Shown above the bundle list. Leave blank to hide it.'),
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
                        TextInput::make('paystack_webhook_secret')
                            ->label('Paystack webhook signing secret')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Optional whsec_ secret for timestamped Paystack-Signature events. Stored encrypted. During key rotation, separate active secrets with commas.'),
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
                                'korba' => 'Korba Xchange',
                                'datasitebuilder' => 'Data Site Builder',
                            ])
                            ->live()
                            ->required()
                            ->helperText('Live checkout is blocked until the selected supplier key, Paystack mode, mapped costs and status recovery are configured.'),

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

                    Tabs\Tab::make('Korba Xchange')->schema([
                        Select::make('korba_environment')
                            ->label('Korba environment')
                            ->options(['sandbox' => 'Sandbox', 'production' => 'Production'])
                            ->default('sandbox')
                            ->required()
                            ->helperText('New accounts start in sandbox. Production remains blocked unless KORBA_LIVE_ENABLED is deliberately enabled on the server.'),
                        TextInput::make('korba_client_id')
                            ->label('Client ID')
                            ->numeric()
                            ->helperText('From Korba Xchange → API/Website Credentials.'),
                        TextInput::make('korba_client_key')
                            ->label('Client key')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Stored encrypted. Leave blank to keep the current key.'),
                        TextInput::make('korba_secret_key')
                            ->label('Secret key')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Stored encrypted. Leave blank to keep the current key.'),
                        TextInput::make('korba_callback_url')
                            ->label('Callback URL')
                            ->url()
                            ->helperText('Use a public HTTPS address. Korba callbacks only trigger a server-side status check.'),
                    ]),

                    Tabs\Tab::make('Data Site Builder API')->schema([
                        Select::make('datasitebuilder_environment')
                            ->label('Supplier environment')
                            ->options(['test' => 'Test sandbox', 'live' => 'Live'])
                            ->default('test')
                            ->required()
                            ->helperText('Test orders use only an rd_test_ key. Live orders use only an rd_live_ key.'),
                        TextInput::make('datasitebuilder_test_api_key')
                            ->label('Sandbox API key')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Use an rd_test_ key. Stored encrypted. Leave blank to keep the saved key.'),
                        TextInput::make('datasitebuilder_live_api_key')
                            ->label('Live API key')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Use an rd_live_ key. Stored encrypted. Your previously saved key is preserved if this is blank.'),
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
                                'accepted' => 'Accepted, awaiting delivery confirmation',
                                'unknown' => 'Uncertain outcome (reconcile, do not retry)',
                            ])
                            ->helperText('Only used when the delivery driver is Mock. Lets you rehearse failures safely.'),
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
        $settings->set('business.delivery_notice', $state['business_delivery_notice'] ?? '');
        $settings->set('business.ussd', $state['business_ussd']);
        $settings->set('business.whatsapp', $state['business_whatsapp']);
        $settings->set('whatsapp.enabled', (bool) ($state['whatsapp_enabled'] ?? false), 'whatsapp');
        $settings->set('whatsapp.phone_number_id', $state['whatsapp_phone_number_id'] ?? null, 'whatsapp');
        $settings->set('ai.model', $state['ai_model'] ?? 'claude-sonnet-4-6', 'ai');
        $settings->set('social.n8n_webhook', $state['n8n_webhook'] ?? null, 'social');

        $settings->set('korba.environment', $state['korba_environment'] ?? 'sandbox', 'korba');
        $settings->set('korba.client_id', $state['korba_client_id'] ?? null, 'korba');
        $settings->set('korba.callback_url', $state['korba_callback_url'] ?? null, 'korba');
        $settings->set('datasitebuilder.environment', $state['datasitebuilder_environment'] ?? 'test', 'datasitebuilder');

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

        foreach ([
            'whatsapp_access_token' => ['whatsapp.access_token', 'whatsapp'],
            'whatsapp_verify_token' => ['whatsapp.verify_token', 'whatsapp'],
            'ai_api_key' => ['ai.api_key', 'ai'],
            'paystack_secret' => ['payments.paystack_secret', 'payments'],
            'paystack_webhook_secret' => ['payments.paystack_webhook_secret', 'payments'],
            'korba_client_key' => ['korba.client_key', 'korba'],
            'korba_secret_key' => ['korba.secret_key', 'korba'],
            'datasitebuilder_api_key' => ['datasitebuilder.api_key', 'datasitebuilder'],
            'datasitebuilder_test_api_key' => ['datasitebuilder.test_api_key', 'datasitebuilder'],
            'datasitebuilder_live_api_key' => ['datasitebuilder.live_api_key', 'datasitebuilder'],
            'delivery_auth_token' => ['delivery.auth_token', 'delivery'],
            'sms_api_key' => ['sms.api_key', 'sms'],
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
