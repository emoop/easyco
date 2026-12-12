<?php

namespace App\Filament\Design\Zones;

use App\Http\Controllers\Storefront\DesignPreviewController;
use App\Settings\AppearanceSettings as Appearance;
use App\Storefront\Appearance\AppearanceWriter;
use App\Storefront\Appearance\BannerDrafts;
use App\Storefront\Design\FieldKinds;
use App\Support\StoreDateTime;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The «Топбанер» zone of the Design screen (DS-2b, DS-5): a FORM zone, no tree. Since DS-5 the banner has a DRAFT like every zone (`banner.draft`, App\Storefront\Appearance\BannerDrafts): «Приложи» stores the
 * working copy, «Публикувай» stores it through AppearanceWriter (the very code the «Облик» page still saves live with) and forgets the draft. The preview is the home page with the draft banner (a signed
 * preview). The fields and their rules are the «Облик» page's: a plain text of at most 160 characters (required while
 * the banner is on), a link that is a path in the shop or an https address, a link label of at most 40, two `#rrggbb` colours, an optional start and end (the end after the start), and the
 * same non-blocking contrast warning.
 */
final class TopbarZone implements DesignZone
{
    /** @var list<string> the panel's values */
    private const KEYS = ['enabled', 'text', 'url', 'link_label', 'text_color', 'bg_color', 'starts_at', 'ends_at'];

    public function key(): string
    {
        return 'topbar';
    }

    public function mode(): string
    {
        return self::FORM;
    }

    public function layouts(): array
    {
        return [];
    }

    public function hasDevices(): bool
    {
        return false;
    }

    public function schemaView(): string
    {
        return 'filament.pages.design.partials.schema-topbar';
    }

    public function previewTitle(): string
    {
        return (string) __('design.preview.topbar');
    }

    public function hasDraft(): bool
    {
        return true;
    }

    public function previewNote(): ?string
    {
        return null;
    }

    /** The PUBLISHED banner as the panel's values (what the shop prints now), raw. @return array<string, mixed> */
    private function publishedValues(): array
    {
        $now = AppearanceWriter::current();

        return [
            'enabled' => (bool) $now['banner_enabled'], 'text' => (string) $now['banner_text'], 'url' => (string) $now['banner_url'], 'link_label' => (string) $now['banner_link_label'],
            'text_color' => $now['c_banner_text'], 'bg_color' => $now['c_banner_bg'], 'starts_at' => $now['banner_starts_at'], 'ends_at' => $now['banner_ends_at'],
        ];
    }

    /** The stored draft as validated values, or null when there is none (or it does not validate). @return array<string, mixed>|null */
    private function draftValues(): ?array
    {
        $raw = BannerDrafts::raw();

        if ($raw === null) {
            return null;
        }

        [$clean, $errors] = $this->validate(['values' => $raw]);

        return $errors === [] ? $clean : null;
    }

    /** The published banner, normalised exactly like a draft (so the two compare). @return array<string, mixed> */
    private function normalisedPublished(): array
    {
        return $this->validate(['values' => $this->publishedValues()])[0];
    }

    public function hasUnpublishedChanges(): bool
    {
        $draft = $this->draftValues();

        return $draft !== null && $draft != $this->normalisedPublished();
    }

    public function load(): array
    {
        return ['values' => $this->draftValues() ?? $this->publishedValues()];
    }

    /** The home page with the working copy of the banner (a signed preview); the frame is fetched again after every «Приложи». */
    public function previewUrl(): string
    {
        return DesignPreviewController::previewUrl('topbar');
    }

    public function previewScroll(): string
    {
        return '';
    }

    public function rows(array $tree, string $layout): array
    {
        return [];
    }

    public function rowName(array $row, string $layout): string
    {
        return '';
    }

    public function cellName(array $cell, string $layout): string
    {
        return '';
    }

    public function typeLabel(string $type): string
    {
        return $type;
    }

    public function summary(array $node): string
    {
        return '';
    }

    public function palette(array $tree, string $layout, ?string $cellId): array
    {
        return [];
    }

    public function newNode(string $type, string $layout, string $id): array
    {
        return [];
    }

    public function structureProblem(array $tree): ?string
    {
        return null;
    }

    public function propsComponents(array $tree, string $layout, ?array $selected): array
    {
        return [Section::make(__('design.topbar.title'))->schema([
            Toggle::make('enabled')->label(__('appearance.fields.banner_enabled')),
            TextInput::make('text')->label(__('appearance.fields.banner_text'))->maxLength(Appearance::BANNER_TEXT_MAX)->hint(static fn ($state): string => __('appearance.counter', ['count' => mb_strlen((string) $state), 'max' => Appearance::BANNER_TEXT_MAX])),
            TextInput::make('url')->label(__('appearance.fields.banner_url'))->afterLabel(\App\Filament\Design\InfoHint::make(__('appearance.fields.banner_url_help'), 'banner_url'))->maxLength(500),
            TextInput::make('link_label')->label(__('appearance.fields.banner_link_label'))->afterLabel(\App\Filament\Design\InfoHint::make(__('appearance.fields.banner_link_label_help'), 'banner_link_label'))->maxLength(Appearance::BANNER_LABEL_MAX),
            ColorPicker::make('text_color')->label(__('appearance.colors.banner_text'))->hex(),
            ColorPicker::make('bg_color')->label(__('appearance.colors.banner_bg'))->hex(),
            $this->contrast(),
            DateTimePicker::make('starts_at')->timezone(StoreDateTime::pickerTimezone())->label(__('appearance.fields.banner_starts_at'))->seconds(false)->format('Y-m-d H:i'),
            DateTimePicker::make('ends_at')->timezone(StoreDateTime::pickerTimezone())->label(__('appearance.fields.banner_ends_at'))->seconds(false)->format('Y-m-d H:i'),
        ])->columns(1)];
    }

    /** The contrast warning under the pair: shown only when both colours are valid and the ratio is under 4.5. Never blocks a save. */
    private function contrast(): Text
    {
        return Text::make(static fn (Get $get): string => (string) __('appearance.contrast_warning', ['ratio' => number_format(Appearance::contrastRatio((string) $get('text_color'), (string) $get('bg_color')), 2)]))
            ->color('warning')
            ->size('sm')
            ->visible(static fn (Get $get): bool => Appearance::isHex($get('text_color')) && Appearance::isHex($get('bg_color'))
                && Appearance::contrastRatio((string) $get('text_color'), (string) $get('bg_color')) < Appearance::MIN_CONTRAST);
    }

    public function propsState(array $tree, string $layout, ?array $selected): array
    {
        return $tree['values'] ?? [];
    }

    public function applyProps(array $tree, string $layout, ?array $selected, array $raw): array
    {
        $values = [];

        foreach (self::KEYS as $key) {
            $value = $raw[$key] ?? ($key === 'enabled' ? false : null);
            $values[$key] = $key === 'enabled' ? (bool) $value : (is_string($value) ? $value : ($value === null ? null : (string) $value));
        }

        $tree['values'] = $values;

        return $tree;
    }

    public function validate(array $tree): array
    {
        $v = $tree['values'] ?? [];
        $errors = [];
        $out = ['enabled' => (bool) ($v['enabled'] ?? false)];
        $fail = static function (string $path, string $code, array $params = []) use (&$errors): void {
            $errors[$path] ??= (string) __('design.topbar.errors.'.$code, $params);
        };

        $text = trim((string) ($v['text'] ?? ''));
        $out['text'] = $text;

        if (mb_strlen($text) > Appearance::BANNER_TEXT_MAX) {
            $fail('text', 'too_long', ['max' => Appearance::BANNER_TEXT_MAX]);
        } elseif ($text !== '' && ! FieldKinds::isPlain($text)) {
            $fail('text', 'not_plain');
        } elseif ($text === '' && $out['enabled']) {
            $fail('text', 'required');
        }

        $url = trim((string) ($v['url'] ?? ''));
        $out['url'] = $url;

        if (mb_strlen($url) > 500) {
            $fail('url', 'too_long', ['max' => 500]);
        } elseif ($url !== '' && ! Appearance::isSafeBannerUrl($url)) {
            $errors['url'] ??= (string) __('appearance.errors.url');
        }

        $label = trim((string) ($v['link_label'] ?? ''));
        $out['link_label'] = $label;

        if (mb_strlen($label) > Appearance::BANNER_LABEL_MAX) {
            $fail('link_label', 'too_long', ['max' => Appearance::BANNER_LABEL_MAX]);
        } elseif ($label !== '' && ! FieldKinds::isPlain($label)) {
            $fail('link_label', 'not_plain');
        }

        foreach (['text_color' => 'banner_text', 'bg_color' => 'banner_bg'] as $key => $name) {
            $color = $v[$key] ?? null;
            $color = is_string($color) && $color !== '' ? $color : (string) Appearance::COLORS[$name][2];

            if (! Appearance::isHex($color)) {
                $errors[$key] ??= (string) __('appearance.errors.color');
                $out[$key] = $color;

                continue;
            }

            $out[$key] = strtolower($color);
        }

        // VAL-1: read by StoreDateTime::parse() (the store's wall clock; the pickers are pinned so they convert nothing) and stored as
        // that wall clock, 'Y-m-d H:i' — what StorefrontAppearance::banner() reads back the same way
        foreach (['starts_at', 'ends_at'] as $key) {
            $date = trim((string) ($v[$key] ?? ''));
            $out[$key] = $date === '' ? null : $date;

            if ($date !== '') {
                $instant = StoreDateTime::tryParse($date);
                $instant === null ? $fail($key, 'bad_date') : $out[$key] = substr((string) StoreDateTime::toStoreText($instant), 0, 16);
            }
        }

        if ($out['starts_at'] !== null && $out['ends_at'] !== null && ! isset($errors['starts_at'], $errors['ends_at']) && strcmp($out['ends_at'], $out['starts_at']) <= 0) {
            $errors['ends_at'] = (string) __('appearance.errors.ends_before_starts');
        }

        return [$out, $errors];
    }

    public function locate(array $tree, string $path): ?array
    {
        return in_array($path, self::KEYS, true) ? ['kind' => 'form', 'id' => 'topbar', 'field' => $path] : null;
    }

    public function fieldPath(array $at): ?string
    {
        return $at['field'];
    }

    public function warnings(array $stored): array
    {
        $ratio = Appearance::contrastRatio((string) $stored['text_color'], (string) $stored['bg_color']);

        return $ratio < Appearance::MIN_CONTRAST ? [(string) __('appearance.contrast_warning', ['ratio' => number_format($ratio, 2)])] : [];
    }

    /** «Приложи»: the working copy is stored; a copy equal to the published banner is no draft (the key is forgotten). The shop is not touched. */
    public function save(array $stored): void
    {
        $stored == $this->normalisedPublished() ? BannerDrafts::forget('draft_equal') : BannerDrafts::save($stored);
    }

    /** «Публикувай»: the SAME save the «Облик» page makes (the colours and fonts it does not show stay as they are); the draft is then forgotten. */
    public function publish(array $stored): void
    {
        AppearanceWriter::save(array_replace(AppearanceWriter::current(), [
            'banner_enabled' => $stored['enabled'], 'banner_text' => $stored['text'], 'banner_url' => $stored['url'], 'banner_link_label' => $stored['link_label'],
            'banner_starts_at' => $stored['starts_at'], 'banner_ends_at' => $stored['ends_at'],
            'c_banner_text' => $stored['text_color'], 'c_banner_bg' => $stored['bg_color'],
        ]));

        BannerDrafts::forget('published');
    }

    public function discard(): void
    {
        BannerDrafts::forget('discarded');
    }
}
