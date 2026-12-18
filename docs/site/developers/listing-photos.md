---
title: Listing photos
description: "Print sharp listing photos: suggest sizes with the image-sizes theme support, and print each photo with osc_resource_image()."
sidebar:
  order: 38
since: "7.3"
---

Each listing photo is kept in up to four sizes: Thumbnail, Preview, Normal and, when the site
keeps originals, the Original. Photos are never enlarged, so a small photo has fewer sizes.
Core knows the real size of every file, so it can print an `<img>` that lists them all and
lets the browser pick one.

## Print a photo

Inside the `osc_has_item_resources()` loop:

```php
<?php echo osc_resource_image(['sizes' => '(min-width: 1100px) 770px, 100vw', 'loading' => 'eager']); ?>
```

It returns the tag; it does not print it. The tag has `src`, `srcset`, `sizes`, `width` and `height`
(of `src`, so the page does not jump), `loading="lazy"` and `decoding="async"`. Say how wide the photo is on screen with `sizes`; the
default is `100vw`. Other arguments: `photo` (a `t_resource` row or a REST Photo; default the
current photo), `src` (`thumbnail`, `preview`, `normal` or `original`; default `preview`), `class`,
`alt`, `fetchpriority` and `attrs` (extra attributes).

For a gallery or lightbox script, `osc_resource_image_data()` returns `src`, `srcset`, `width`,
`height`, `full` (the largest file) and `alt`. Swap `srcset` as well as `src` when you change the
photo, or the browser keeps the old file. The values are raw, and `alt` is the listing title by
default: print them with `osc_esc_html()`, or `json_encode()` them with `JSON_HEX_TAG` and set them
as text or attributes, never with `innerHTML`.

A photo whose size is not recorded yet (photos from before 7.3, and every photo while a rebuild
waits) has one file: `srcset` is empty and `width` and `height` are 0, and the tag leaves them out.

The original is listed only when the site keeps originals and sets no watermark, because the
original has no watermark.

`osc_resource_url()`, `osc_resource_preview_url()` and the other URL helpers still work.

## Suggest sizes

A theme says which sizes it needs:

```php
osc_add_theme_support('image-sizes', [
    'thumbnail' => '480x360',
    'preview'   => '960x720',
    'normal'    => '1600x1200',
]);
```

Keys are `thumbnail`, `preview` and `normal`; values are `WIDTHxHEIGHT`. Unknown keys and bad
values are ignored. A child theme's sizes win per key, and a key it leaves out takes the parent's value.

Write the sizes as a literal array of strings in `functions.php`. Core reads that file without
running it when a theme is switched on, so sizes built from a constant, variable or function are
not seen then; the Media screen still shows them.

Core never changes the sizes on its own, except on a new install or a site with no listing
photos. Otherwise the admin sees "Your new theme suggests other photo sizes" and adopts them with
Use suggested sizes in Settings, Media. Changing the sizes there rebuilds every photo in the
background. Photos uploaded without keeping the full size cannot get larger than they are.

New sites start with 480x360, 960x720 and 1600x1200. An install that switches to a theme with
other sizes rebuilds the example photos in the background.
