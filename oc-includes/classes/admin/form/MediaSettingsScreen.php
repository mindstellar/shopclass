<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\admin\form;

use mindstellar\admin\ui\FormSpec;
use mindstellar\base\SettingsScreen;
use mindstellar\image\Formats;
use mindstellar\image\ImageSizes;
use mindstellar\image\ImagickEngine;
use mindstellar\image\Processor;
use mindstellar\image\WatermarkText;
use Params;

/**
 * The media screen: image sizes, upload restrictions and the watermark.
 *
 * The watermark type is not stored. It is read back from which of watermark_text and
 * watermark_image holds something, and it is the master both watermark blocks depend on.
 * What a type clears, the text options JSON and the uploaded PNG are the page's after_save.
 * A PNG that is not one is refused in validation, so a bad file writes nothing at all.
 *
 * @package mindstellar\admin\form
 */
final class MediaSettingsScreen extends SettingsScreen
{
    public const PAGE_ID = 'core.settings_media';

    /** The radio both watermark blocks hang off. */
    public const TYPE = 'watermark_type';

    /** The file control, named as the screen has always named it. */
    public const UPLOAD = 'watermark_image';

    /** What jpeg_quality holds when nothing between 1 and 100 was given. */
    public const DEFAULT_JPEG_QUALITY = 82;

    /** Width x height, lower-cased, both above 0: what Processor::parseSize() accepts. */
    private const DIMENSION = '/^[1-9][0-9]*x[1-9][0-9]*$/';

    /** The text options JSON, each with what a missing or empty entry reads as. */
    private const TEXT_OPTIONS = array(
        'background_color' => '#000000',
    );

    /** @var int|null the PHP limit maxSizeKb was lowered to on the last save, if it was */
    private static ?int $lowered = null;

    /** @var bool whether the last save had a PNG it could not put in place */
    private static bool $uploadFailed = false;

    protected static function declareFields(): void
    {
        $imagick  = extension_loaded('imagick');
        $gd       = function_exists('gd_info') ? gd_info() : array();
        $freeType = array_key_exists('FreeType Support', $gd);
        $places   = array(
            'tl'     => __('Top Left'),
            'tc'     => __('Top Centre'),
            'tr'     => __('Top Right'),
            'ml'     => __('Middle Left'),
            'centre' => __('Centre'),
            'mr'     => __('Middle Right'),
            'bl'     => __('Bottom Left'),
            'bc'     => __('Bottom Centre'),
            'br'     => __('Bottom Right'),
            'tile'   => __('Tiled across the photo'),
        );

        $form = CoreSettings::page(self::PAGE_ID, __('Media Settings'))
            ->onValidate(static function (array $values) {
                return ($values[self::TYPE] ?? '') === 'image' ? self::uploadError() : null;
            })
            ->onAfterSave(static function (array $values) {
                self::applyWatermark($values);
                ImageSizes::clearNoteIfAdopted();
            })
            ->group(__('Image sizes'))
            ->custom('sizes_intro', static function () {
                echo '<p class="form-intro">';
                _e('The largest <b>width</b> × <b>height</b> in pixels for each size.');
                echo '</p>';
            })
                ->set('row', false);

        self::dimension($form, 'dimThumbnail', __('Thumbnail size'), 'thumbnail');
        self::dimension($form, 'dimPreview', __('Preview size'), 'preview');
        self::dimension($form, 'dimNormal', __('Normal size'), 'normal');

        $form
            ->checkbox('keep_original_image', __('Keep the photo at its full size.'), __('Uses more disk space. Camera metadata is dropped.'))
                ->rowLabel(__('Original size'))
                ->set('id', 'keep_original_image')
            ->checkbox(
                'browser_resize',
                __('Shrink photos in the browser before upload.'),
                __('Photos upload faster. With full size kept, only photos over the maximum size are shrunk.')
            )
                ->rowLabel(__('Browser resize'))
                ->set('id', 'browser_resize')
            ->group(__('Restrictions'))
            ->select('image_format', __('Photo format'), self::formats(), __('For new photos only. WebP is about a third smaller than JPEG and keeps transparency.'))
                ->default('original')
            ->number(
                'jpeg_quality',
                __('Photo quality'),
                __('1 is the smallest file, 100 the best quality. 82 is a good balance.')
            )
                ->set('min', 1)
                ->set('max', 100)
                ->default(self::DEFAULT_JPEG_QUALITY)
                // Corrected rather than refused, as the screen always did.
                ->sanitize(static function ($value) {
                    return self::jpegQuality($value);
                })
            ->checkbox(
                'force_aspect_image',
                __('Keep each photo\'s own shape (recommended)'),
                __('Photos are only made smaller. When off, empty space is white in JPEG and see-through in PNG and WebP.')
            )
                ->rowLabel(__('Photo shape'))
                ->set('id', 'force_aspect_image')
            ->number('maxSizeKb', __('Maximum size'))
                ->required()
                ->set('min', 1)
                ->suffix(__('KB'))
                ->set('help_html', self::sizeHelp(self::uploadLimitKb()))
                ->sanitize(static function ($value) {
                    return self::maxSize($value);
                })
                ->validate(static function ($value, array $field) {
                    return is_int($value) ? null : sprintf(__('%s must be a whole number'), $field['label']);
                })
            ->checkbox('use_imagick', __('Use ImageMagick instead of GD library'))
                ->rowLabel(__('ImageMagick'))
                ->set('id', 'use_imagick')
                ->disabled(!$imagick)
                ->set(
                    'help_html',
                    ($imagick
                        ? ''
                        : \mindstellar\admin\ui\Form::callout('danger', __('ImageMagick library is not loaded'), array('block' => false, 'tag' => 'span')) . ' ')
                    . osc_esc_html(__('Faster and lighter than GD.'))
                )
                // A checkbox ignores a sanitiser, so the switch is held off here instead: a
                // library that is not loaded cannot be the one images are made with.
                ->persist(static function ($value) {
                    return $value && extension_loaded('imagick') ? '1' : '0';
                })
            ->group(__('Watermark'))
            // @phpstan-ignore argument.type (options may carry a label and id per choice)
            ->radio(self::TYPE, __('Watermark type'), array(
                'none'  => array('label' => __('None'), 'id' => 'watermark_none'),
                'text'  => array(
                    'label'       => __('Text'),
                    'id'          => 'watermark_text',
                    'disabled'    => !$freeType,
                    'custom_html' => $freeType ? '' : \mindstellar\admin\ui\Form::callout('danger', sprintf(
                        __('Freetype library is required. How to <a target="_blank" rel="noopener" href="%s">install/configure</a>'),
                        'https://www.php.net/manual/en/image.installation.php'
                    ), array('block' => false, 'html' => true, 'tag' => 'span')),
                ),
                'image' => array('label' => __('Image'), 'id' => 'watermark_image'),
            ))
                ->persist(false);

        self::boxOpen($form, 'text', 'watermark_text_box', __('Watermark Text Settings'), 'table-backoffice-form');
        $form
            ->text('watermark_text', __('Watermark Text'))
                ->dependsOn(self::TYPE, 'text');
        $form
            ->color('watermark_text_color', __('Text Color'))
                ->set('id', 'colorpickerField1')
                ->dependsOn(self::TYPE, 'text')
            ->color('background_color', __('Outline Color'), __('Drawn around the text, so it reads on light and dark photos.'))
                ->set('id', 'colorpickerField2')
                ->dependsOn(self::TYPE, 'text')
                ->persist(false)
            ->custom('watermark_preview', static function () {
                self::preview();
            })
                ->set('row', false)
            ->select('watermark_text_place', __('Position'), $places)
                ->set('id', 'watermark_text_place')
                ->column('watermark_place')
                ->dependsOn(self::TYPE, 'text');
        self::boxClose($form, 'text');

        self::boxOpen($form, 'image', 'watermark_image_box', __('Watermark Image Settings'));
        $form
            ->custom('watermark_image_file', static function () {
                osc_admin_field(array(
                    'type'      => 'file',
                    'id'        => 'watermark_image_file',
                    'name'      => self::UPLOAD,
                    'label'     => __('Image'),
                    'attrs'     => array('accept' => 'image/png'),
                    'help_html' => (osc_is_watermark_image()
                        ? '<img width="100" alt="" src="' . osc_esc_html(
                            osc_base_url() . str_replace(osc_base_path(), '', osc_uploads_path()) . 'watermark.png'
                        ) . '"><br>'
                        : '')
                        . osc_esc_html(__('PNG only. It covers at most 40% of a photo\'s width or height.')),
                ));
            })
                ->set('row', false)
            ->select('watermark_image_place', __('Position'), $places)
                ->set('id', 'watermark_image_place')
                ->column('watermark_place')
                ->dependsOn(self::TYPE, 'image');
        self::boxClose($form, 'image');

        $form
            ->number('watermark_opacity', __('Opacity'), __('100 is solid. Lower lets the photo show through the mark.'))
                ->set('min', Processor::OPACITY_MIN)
                ->set('max', 100)
                ->set('step', 5)
                ->suffix('%')
                ->default(100)
                ->dependsOn(self::TYPE, array('text', 'image'))
                ->sanitize(static function ($value) {
                    return Processor::opacity($value);
                })
            ->custom('watermark_clear', static function () {
                echo '<div class="clear"></div>';
            })
                ->set('row', false)
            ->register();
    }

    /**
     * What the view needs to draw the form.
     *
     * @param array<string,mixed>|null $values values a rejected save is handing back, or null
     *                                         for the stored ones
     *
     * @return array<string,mixed> view variables for osc_admin_settings_form()
     */
    public static function formVars(?array $values = null): array
    {
        $pageId = self::register();

        $stored = osc_settings_values($pageId);
        $stored[self::TYPE] = osc_is_watermark_image() ? 'image' : (osc_is_watermark_text() ? 'text' : 'none');
        $stored = self::textOptions() + $stored;

        $quality = (int)$stored['jpeg_quality'];
        $stored['jpeg_quality'] = $quality < 1 || $quality > 100 ? self::DEFAULT_JPEG_QUALITY : $quality;
        $stored['use_imagick']  = ImagickEngine::enabled();

        // A refused save posts no value for a block whose type was not chosen; the stored one
        // is what that block shows if the admin switches back to it.
        return CoreSettings::vars(
            $pageId,
            'media_post',
            $values === null ? $stored : $values + $stored,
            array('name' => 'media_form', 'upload' => true)
        );
    }

    /**
     * The smallest upload PHP will take -- upload_max_filesize, post_max_size and
     * memory_limit -- in kilobytes. A zero or negative setting is no limit.
     *
     * @return int
     */
    public static function uploadLimitKb(): int
    {
        $limits = array();
        foreach (array('upload_max_filesize', 'post_max_size', 'memory_limit') as $setting) {
            $kb = self::sizeToKb((string)ini_get($setting));
            if ($kb > 0) {
                $limits[] = $kb;
            }
        }

        return $limits === array() ? PHP_INT_MAX : min($limits);
    }

    /**
     * A php.ini-style size ("8M", "1G", "512K") in kilobytes. A bare number is bytes, as
     * php.ini reads it.
     *
     * @param string $size
     *
     * @return int
     */
    public static function sizeToKb(string $size): int
    {
        return intdiv(\mindstellar\utility\Formatting::iniBytes($size), 1024);
    }

    /**
     * The callout under the maximum size naming PHP's limit, or nothing when PHP sets none.
     *
     * @param int $limitKb an uploadLimitKb() answer
     *
     * @return string
     */
    public static function sizeHelp(int $limitKb): string
    {
        if ($limitKb === PHP_INT_MAX) {
            return '';
        }

        return \mindstellar\admin\ui\Form::callout(
            'warning',
            sprintf(__('Maximum size PHP configuration allows: %d KB'), $limitKb),
            array('block' => false, 'tag' => 'span')
        );
    }

    /**
     * The PHP limit the last save lowered maxSizeKb to, or null when it did not.
     *
     * @return int|null
     */
    public static function lowered(): ?int
    {
        return self::$lowered;
    }

    /**
     * Whether the last save had a valid PNG that could not be moved into place.
     *
     * @return bool
     */
    public static function uploadFailed(): bool
    {
        return self::$uploadFailed;
    }

    /**
     * The photo formats offered. WebP only where PHP can write it.
     *
     * @return array<string,string>
     */
    private static function formats(): array
    {
        $formats = array('original' => __('Keep the original format'), 'jpeg' => __('Save as JPEG'));
        if (Processor::site()->engine()->canWrite('webp')) {
            $formats['webp'] = __('Save as WebP');
        }

        return $formats;
    }

    /**
     * An image size box: lower-cased and stripped, and refused unless it is width x height.
     * The browser has always refused the same shape.
     *
     * @param FormSpec $form
     * @param string   $name
     * @param string   $label
     * @param string   $size   thumbnail, preview or normal: the size a theme may suggest for it
     *
     * @return void
     */
    private static function dimension(FormSpec $form, string $name, string $label, string $size): void
    {
        $field = $form->text($name, $label)
            ->width('num')
            ->required()
            ->set('attrs', array('pattern' => '[1-9][0-9]*[xX][1-9][0-9]*'))
            ->set('pattern', self::DIMENSION)
            ->sanitize(static function ($value) {
                return strtolower(trim(\mindstellar\utility\Sanitize::stripTags((string)$value)));
            });

        $suggested = self::suggested()[$size] ?? null;
        if ($suggested !== null) {
            $field->set('help_html', osc_esc_html(sprintf(__('Your theme suggests %s'), str_replace('x', ' × ', $suggested))));
        }
    }

    /**
     * The sizes the active theme suggests that the site does not use yet.
     *
     * @return array<string,string> thumbnail|preview|normal => 'WxH'
     */
    public static function suggested(): array
    {
        return ImageSizes::differing();
    }

    /**
     * Open a watermark block: the div the screen has always shown and hidden, now by the
     * shared conditional-field attribute, and its heading.
     *
     * @param FormSpec $form
     * @param string   $type  the watermark type that shows it
     * @param string   $id
     * @param string   $title
     * @param string   $class
     *
     * @return void
     */
    private static function boxOpen(FormSpec $form, string $type, string $id, string $title, string $class = ''): void
    {
        $form
            ->custom($type . '_box_open', static function (array $spec) use ($type, $id, $title, $class) {
                $values = json_encode(array($type), JSON_HEX_AMP | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
                echo '<div id="' . osc_esc_html($id) . '"'
                     . ($class === '' ? '' : ' class="' . osc_esc_html($class) . '"')
                     . ' data-osc-depends="' . self::TYPE . '"'
                     . ' data-osc-depends-value="' . osc_esc_html($values) . '"'
                     . (($spec['values'][self::TYPE] ?? '') === $type ? '' : ' hidden') . '>';
                osc_admin_section_heading($title, 'subsection');
            })
            ->set('row', false);
    }

    /**
     * Close a block opened by boxOpen().
     *
     * @param FormSpec $form
     * @param string   $type
     *
     * @return void
     */
    private static function boxClose(FormSpec $form, string $type): void
    {
        $form
            ->custom($type . '_box_close', static function () {
                echo '</div>';
            })
            ->set('row', false);
    }

    /**
     * The stored text watermark, drawn as the site will stamp it. Only once one is saved.
     *
     * @return void
     */
    private static function preview(): void
    {
        if (!osc_is_watermark_text() || !osc_watermark_text_color()) {
            return;
        }
        $path = WatermarkText::create((string) osc_watermark_text(), (string) osc_watermark_text_color());
        if ($path === '') {
            return;
        }
        osc_admin_form_row_open(__('Preview Watermark'));
        echo '<div class="help-box"><img src="'
             . osc_esc_html(osc_base_url() . str_replace(osc_base_path(), '', $path)) . '"/></div>';
        osc_admin_form_row_close();
    }

    /**
     * The text options as the form shows them: the stored JSON, with a missing or empty entry
     * read as its default.
     *
     * @return array<string,string>
     */
    private static function textOptions(): array
    {
        $stored  = json_decode((string)\Preference::getInstance()->get('watermark_text_options'), true);
        $stored  = is_array($stored) ? $stored : array();
        $options = array();
        foreach (self::TEXT_OPTIONS as $name => $default) {
            $options[$name] = empty($stored[$name]) ? $default : (string)$stored[$name];
        }

        return $options;
    }

    /**
     * A JPEG quality libgd and imagick both accept, or the default.
     *
     * @param mixed $value
     *
     * @return int
     */
    private static function jpegQuality($value): int
    {
        $quality = (int)$value;

        return $quality < 1 || $quality > 100 ? self::DEFAULT_JPEG_QUALITY : $quality;
    }

    /**
     * A maximum size in kilobytes, lowered to what PHP will accept. Anything that is not
     * digits is handed on for validation to refuse.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    private static function maxSize($value)
    {
        self::$lowered = null;
        $value         = (string)$value;
        if (!preg_match('/^[0-9]+$/', $value)) {
            return is_numeric($value) ? (float)$value : $value;
        }

        $limit = self::uploadLimitKb();
        if ((int)$value > $limit) {
            self::$lowered = $limit;

            return $limit;
        }

        return (int)$value;
    }

    /**
     * The watermark file posted with this request, or null when none was.
     *
     * @return array<string,mixed>|null
     */
    private static function upload(): ?array
    {
        $file = Params::getFiles(self::UPLOAD);
        if (!is_array($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        return $file;
    }

    /**
     * Why the posted watermark cannot be taken, or null when it can or there is none.
     *
     * @return string|null
     */
    private static function uploadError(): ?string
    {
        $file = self::upload();
        if ($file === null) {
            return null;
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || $file['tmp_name'] === '') {
            return _m('There was a problem uploading the watermark image');
        }

        $info = Formats::info($file['tmp_name']);
        if ($info === null || $info['mime'] !== 'image/png') {
            return _m('The watermark image has to be a .PNG file');
        }

        return \mindstellar\storage\UploadMimes::tooManyPixels($file['tmp_name'])
            ? \mindstellar\storage\UploadMimes::tooManyPixelsMessage()
            : null;
    }

    /**
     * The page's effect: clear what the chosen type does not use, write the text options,
     * and put a new PNG in place.
     *
     * @param array<string,mixed> $values the values that were written
     *
     * @return void
     */
    private static function applyWatermark(array $values): void
    {
        self::$uploadFailed = false;

        switch ($values[self::TYPE] ?? '') {
            case 'none':
                osc_set_preference('watermark_text_color', '');
                osc_set_preference('watermark_text', '');
                osc_set_preference('watermark_image', '');
                break;
            case 'text':
                osc_set_preference('watermark_image', '');
                $options = array();
                foreach (array_keys(self::TEXT_OPTIONS) as $name) {
                    $options[$name] = (string)($values[$name] ?? '');
                }
                osc_set_preference('watermark_text_options', json_encode($options));
                break;
            case 'image':
                osc_set_preference('watermark_text_color', '');
                osc_set_preference('watermark_text', '');
                $file = self::upload();
                if ($file === null) {
                    break;
                }
                // Checked again: a before_save listener may have switched the type to image
                // after validation, which only checks the file for a submitted image type.
                $error = self::uploadError();
                $path  = osc_uploads_path() . '/watermark.png';
                if ($error === null && move_uploaded_file($file['tmp_name'], $path)) {
                    osc_set_preference('watermark_image', $path);
                } else {
                    self::$uploadFailed = true;
                    osc_add_flash_error_message($error ?? _m('There was a problem uploading the watermark image'), 'admin');
                }
                break;
            default:
                break;
        }
    }
}
