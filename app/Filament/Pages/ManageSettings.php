<?php

namespace App\Filament\Pages;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Services\FacebookFeed;
use Filament\Actions\Action;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class ManageSettings extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected string $view = 'filament.pages.manage-settings';

    public const KEYS = [
        'store_name', 'logo', 'icon', 'main_color',
        'footer_text', 'contact_phone', 'whatsapp', 'contact_email', 'contact_address', 'social_links',
        'announcement', 'slider_cache_hours',
        'page_about', 'page_delivery', 'page_privacy', 'page_terms',
        'seo_title', 'seo_description', 'seo_image',
        'header_scripts', 'after_body_scripts', 'footer_scripts',
        'listing_min_profit', 'listing_categories',
        'ordering_enabled', 'closed_message', 'min_order_amount',
        'free_from', 'delivery_estimate',
        'facebook_enabled', 'facebook_default_brand',
    ];

    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('admin.settings');
    }

    public function getTitle(): string
    {
        return __('admin.settings');
    }

    public function mount(): void
    {
        $this->form->fill(collect(self::KEYS)->mapWithKeys(fn ($key) => [$key => Setting::get($key)])->all() + ['facebook_feed_url' => FacebookFeed::url()]);
    }

    public function form(Schema $schema): Schema
    {
        $text = fn (string $name, int $max = 255) => TextInput::make($name)->label(__("admin.fields.$name"))->maxLength($max);
        $url = fn (string $name) => TextInput::make($name)->url()->rule('url:http,https')->maxLength(500);
        // Raster only: SVG can carry script.
        $image = fn (string $name) => FileUpload::make($name)->label(__("admin.fields.$name"))->disk('public')->directory('store')->visibility('public')
            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'image/x-icon', 'image/vnd.microsoft.icon'])->maxSize(2048);
        $code = fn (string $name) => CodeEditor::make($name)->label(__("admin.fields.$name"))->helperText(__("admin.{$name}_help"))
            ->language(Language::Html)->wrap()->rule('max:100000');
        $money = fn (string $name, string $label) => TextInput::make($name)->label($label)->numeric()->required()->minValue(0)->maxValue(1000000);

        return $schema->statePath('data')->components([
            Tabs::make()->persistTabInQueryString()->tabs([
                Tab::make(__('admin.tabs.ordering'))->schema([
                    Toggle::make('ordering_enabled')->label(__('admin.fields.ordering_enabled')),
                    $text('closed_message', 300)->required(),
                    $money('min_order_amount', __('admin.fields.min_order_amount')),
                ]),
                Tab::make(__('admin.tabs.listing'))->schema([
                    Text::make(fn () => __('admin.listed_now', [
                        'count' => number_format(Product::visible()->count()),
                        'total' => number_format(Product::sellable()->count()),
                    ])),
                    $money('listing_min_profit', __('admin.fields.listing_min_profit'))->prefix('₪')
                        ->helperText(__('admin.listing_min_profit_help')),
                    Select::make('listing_categories')->label(__('admin.fields.listing_categories'))
                        ->multiple()->searchable()->options(fn () => self::categoryOptions())
                        ->helperText(__('admin.listing_categories_help')),
                ]),
                Tab::make(__('admin.tabs.shipping'))->schema([
                    $money('free_from.default', __('admin.zones.default')),
                    $money('free_from.Jerusalem', __('admin.zones.Jerusalem')),
                    $money('free_from.Isreal', __('admin.zones.Isreal')),
                    $text('delivery_estimate', 200)->required(),
                ]),
                Tab::make(__('admin.tabs.identity'))->schema([
                    $text('store_name', 60)->required(),
                    $image('logo'),
                    $image('icon'),
                    ColorPicker::make('main_color')->label(__('admin.fields.main_color'))->required()
                        ->rule('regex:/^#[0-9a-fA-F]{6}$/')
                        ->rule(fn () => function (string $attribute, $value, $fail) {
                            if (! self::readableUnderWhite((string) $value)) {
                                $fail(__('admin.errors.color_too_light'));
                            }
                        }),
                ]),
                Tab::make(__('admin.tabs.contact'))->schema([
                    Textarea::make('footer_text')->label(__('admin.fields.footer_text'))->maxLength(300),
                    $text('contact_phone', 40)->tel(),
                    $text('whatsapp', 20)->regex('/^\+?[0-9]{8,15}$/')->helperText(__('admin.whatsapp_help')),
                    $text('contact_email')->email(),
                    $text('contact_address'),
                    Repeater::make('social_links')->label(__('admin.fields.social_links'))->maxItems(8)->defaultItems(0)->schema([
                        TextInput::make('label')->label(__('admin.name'))->required()->maxLength(40),
                        $url('url')->label(__('admin.fields.url'))->required(),
                    ]),
                ]),
                Tab::make(__('admin.tabs.home'))->schema([
                    $text('announcement', 200),
                    TextInput::make('slider_cache_hours')->label(__('admin.fields.slider_cache_hours'))
                        ->helperText(__('admin.slider_cache_help'))->integer()->required()->minValue(0)->maxValue(168),
                ]),
                Tab::make(__('admin.tabs.pages'))->schema(array_map(
                    fn (string $page) => RichEditor::make("page_$page")->label(__("admin.fields.page_$page"))
                        ->toolbarButtons(['bold', 'italic', 'link', 'h2', 'h3', 'bulletList', 'orderedList', 'undo', 'redo']),
                    ['about', 'delivery', 'privacy', 'terms'],
                )),
                Tab::make(__('admin.tabs.seo'))->schema([
                    $text('seo_title', 70),
                    Textarea::make('seo_description')->label(__('admin.fields.seo_description'))->maxLength(160),
                    $image('seo_image'),
                ]),
                Tab::make(__('admin.tabs.custom_code'))->schema([
                    Text::make(__('admin.custom_code_notice'))->color('warning'),
                    $code('header_scripts'),
                    $code('after_body_scripts'),
                    $code('footer_scripts'),
                ]),
                Tab::make(__('admin.tabs.facebook'))->schema([
                    Text::make(__('admin.facebook_help')),
                    Toggle::make('facebook_enabled')->label(__('admin.fields.facebook_enabled')),
                    // Not a setting to save: the address Facebook reads, with its secret key.
                    TextInput::make('facebook_feed_url')->label(__('admin.fields.facebook_feed_url'))->readOnly()->copyable()->dehydrated(false)
                        ->extraInputAttributes(['dir' => 'ltr'])
                        ->suffixAction(Action::make('facebook_new_key')->icon('heroicon-o-arrow-path')->tooltip(__('admin.facebook_new_key'))
                            ->requiresConfirmation()->modalDescription(__('admin.facebook_new_key_help'))
                            ->action(function (Set $set) {
                                Setting::set('facebook_feed_key', null);
                                $set('facebook_feed_url', FacebookFeed::url());
                            })),
                    $text('facebook_default_brand', 100)->helperText(__('admin.facebook_brand_help')),
                    Text::make(fn () => __('admin.facebook_status', [
                        'chosen' => number_format(Product::where('facebook', true)->count()),
                        'sent' => number_format(FacebookFeed::products()->count()),
                        'fetched' => ($at = Setting::get('facebook_fetched_at')) ? Carbon::parse($at)->diffForHumans() : __('admin.never'),
                    ])),
                ]),
            ]),
        ]);
    }

    /** Full path of every category, in the panel's language. */
    public static function categoryOptions(): array
    {
        return app()->getLocale() === 'ar'
            ? Category::pathLabels()->map(fn (array $labels) => implode(' › ', $labels))->all()
            : Category::orderBy('name')->pluck('name', 'id')->all();
    }

    /** WCAG contrast of white text on this colour is at least 4.5:1. */
    public static function readableUnderWhite(string $hex): bool
    {
        if (! preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) {
            return false;
        }

        [$r, $g, $b] = array_map(function (string $pair) {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));

        return 1.05 / (0.2126 * $r + 0.7152 * $g + 0.0722 * $b + 0.05) >= 4.5;
    }

    public function save(): void
    {
        $data = $this->form->getState();

        foreach (self::KEYS as $key) {
            $value = $data[$key] ?? null;
            Setting::set($key, in_array($key, ['social_links', 'listing_categories'], true) ? array_values($value ?? []) : $value);
        }

        // A save may change the period or what is listed: pick the slider again.
        Cache::forget('home.slides');

        Notification::make()->success()->title(__('admin.saved'))->send();
    }
}
