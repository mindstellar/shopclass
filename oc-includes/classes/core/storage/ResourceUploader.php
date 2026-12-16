<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\storage;

use mindstellar\image\Formats;
use mindstellar\image\Image;
use mindstellar\image\Processor;
use mindstellar\model\Resource;
use Throwable;

/**
 * Class ResourceUploader
 *
 * Owner-agnostic upload/delete pipeline for the polymorphic t_resource table.
 * It is the generalised form of the item-only pipeline in
 * ItemActions::uploadItemResources(): validate an image, write the base image
 * plus its variants, record a t_resource row, and fire the storage hooks so the
 * offload queue picks the row up. The item path is intentionally left untouched;
 * new owner types (users, pages, plugin-defined types) go through here.
 *
 * Files live under a per-owner-type directory so the uploads root stays tidy:
 *   oc-content/uploads/{ownerType}/{floor(ownerId/100)}/{pk_i_id}[_variant].{ext}
 * The owner type is slug-validated (Resource::isValidOwnerType) before it is ever
 * used to build a path, so no user-controlled segment reaches the filesystem.
 *
 * @package mindstellar\storage
 */
final class ResourceUploader
{
    /**
     * Re-encode the uploaded source upright at full size, such as the "_original" file next to the variants.
     * A copy stores the upload byte for byte, so anything appended after the image
     * survives on disk under an image extension; re-encoding strips that.
     *
     * @param string $tmpFile  absolute path to the uploaded temp file
     * @param string $destPath absolute path to write the re-encoded original to
     * @param string $extension
     *
     * @return bool false, with nothing left at $destPath, when it could not be written
     */
    public static function saveOriginal(string $tmpFile, string $destPath, string $extension): bool
    {
        $processor = Processor::site();
        try {
            $image = $processor->orient($processor->open($tmpFile));
            $saved = $processor->save($image, $destPath, $extension);
            $processor->engine()->free($image);
        } catch (Throwable $e) {
            $saved = false;
        }
        if (!$saved) {
            @unlink($destPath);
        }

        return $saved;
    }

    /**
     * Write a photo's sizes from its clean normal image. Each smaller size is cut from it and
     * stamped on its own, so the mark is scaled to each one; the normal image is stamped last.
     *
     * @param string               $box      the normal size, "WxH", the mark is drawn for
     * @param array<string,string> $sizes    path => "WxH" for each size below normal
     * @param bool                 $fit      scale down to fit each size, never pad or upscale
     * @param Image|\ImageProcessing $normal   a wrapper, as 7.0 passed, is still taken
     * @param string[]             $unmarked paths in $sizes that never get the mark (thumbnails)
     * @param bool                 $upscale  false never enlarges a size past the normal image
     */
    public static function writeSizes(
        Image|\ImageProcessing $normal,
        string $box,
        string $normalPath,
        array $sizes,
        ?string $extension,
        bool $mark,
        bool $fit = false,
        array $unmarked = [],
        bool $upscale = true
    ): void {
        if ($normal instanceof \ImageProcessing) {
            $normal = $normal->image();
        }
        $processor = Processor::site();
        $engine    = $processor->engine();
        foreach ($sizes as $path => $dims) {
            [$width, $height] = Processor::parseSize($dims);
            $img = $processor->resizeTo($engine->copy($normal), $width, $height, $fit ? true : null, !$fit && $upscale);
            if ($mark && !in_array($path, $unmarked, true)) {
                $img = $processor->siteWatermark($img, $box);
            }
            $processor->save($img, $path, $extension);
            $engine->free($img);
        }
        if ($mark) {
            $normal = $processor->siteWatermark($normal, $box);
        }
        $processor->save($normal, $normalPath, $extension);
        $engine->free($normal);
    }

    /**
     * Validate an image, write its variants and record a t_resource row.
     *
     * $options keys (all optional):
     *   - 'variants'      array  logical-name => 'WxH'. 'normal' is the base file
     *                            ({id}.{ext}); every other name becomes {id}_{name}.
     *                            Defaults to normal/preview/thumbnail at the
     *                            configured item dimensions.
     *   - 'keep_original' bool   also store the untouched source as {id}_original.
     *   - 'watermark'     bool   apply the configured watermark to every size but the thumbnail.
     *   - 'fit'           bool   scale down to fit each size, never pad or upscale.
     *
     * @param string $ownerType
     * @param int    $ownerId
     * @param string $tmpFile   absolute path to the uploaded temp file
     * @param array{variants?:array<string,string>,keep_original?:bool,watermark?:bool,fit?:bool} $options
     *
     * @return array<string,mixed>|false the inserted resource row, or false on any failure
     */
    public function upload(string $ownerType, int $ownerId, string $tmpFile, array $options = array()): array|false
    {
        if (!Resource::isValidOwnerType($ownerType) || !is_file($tmpFile)) {
            return false;
        }

        $processor = Processor::site();
        try {
            $image = $processor->open($tmpFile);
        } catch (Throwable $e) {
            return false;
        }

        $extension = osc_apply_filter('upload_image_extension', $processor->defaultExt($image));
        $mime      = osc_apply_filter('upload_image_mime', Formats::mime($processor->defaultExt($image)));

        $variants = $options['variants'] ?? array(
            'normal'    => osc_normal_dimensions(),
            'preview'   => osc_preview_dimensions(),
            'thumbnail' => osc_thumbnail_dimensions(),
        );
        $keepOriginal = (bool) ($options['keep_original'] ?? false);
        $watermark    = (bool) ($options['watermark'] ?? false);
        $fit          = (bool) ($options['fit'] ?? false);

        $normalTmp = $tmpFile . '_normal';
        $secondary = array(); // suffix ('_preview', ...) => temp path

        try {
            $baseDims = (string) ($variants['normal'] ?? reset($variants));
            [$width, $height] = Processor::parseSize($baseDims);
            $img = $processor->resizeTo($processor->orient($image), $width, $height, $fit ? true : null, !$fit);

            $sizes = array();
            foreach ($variants as $name => $dims) {
                if ($name !== 'normal') {
                    $secondary['_' . $name] = $tmpFile . '_' . $name;
                    $sizes[$tmpFile . '_' . $name] = (string) $dims;
                }
            }
            self::writeSizes($img, $baseDims, $normalTmp, $sizes, $extension, $watermark, $fit, [$tmpFile . '_thumbnail']);
        } catch (Throwable $e) {
            $this->cleanupTemps($tmpFile, $normalTmp, $secondary);

            return false;
        }

        $folder = osc_uploads_path() . $ownerType . '/' . floor($ownerId / 100) . '/';
        $sPath  = str_replace(osc_base_path(), '', $folder);
        $sName  = osc_genRandomPassword();
        $now    = date('Y-m-d H:i:s');

        $id = (new Resource())->insertResource($ownerType, $ownerId, array(
            's_path'         => $sPath,
            's_name'         => $sName,
            's_extension'    => $extension,
            's_content_type' => $mime,
            's_storage'      => 'local',
            'dt_created'     => $now,
        ));

        if ($id === false) {
            $this->cleanupTemps($tmpFile, $normalTmp, $secondary);

            return false;
        }

        if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
            (new Resource())->deleteResourcesIds(array($id));
            $this->cleanupTemps($tmpFile, $normalTmp, $secondary);

            return false;
        }

        $copies = array($normalTmp => $folder . $id . '.' . $extension);
        foreach ($secondary as $suffix => $vtmp) {
            $copies[$vtmp] = $folder . $id . $suffix . '.' . $extension;
        }
        $copied = true;
        foreach ($copies as $from => $to) {
            $copied = $copied && osc_copy($from, $to);
        }
        if (!$copied) {
            array_map(static fn ($to) => @unlink($to), $copies);
            (new Resource())->deleteResourcesIds(array($id));
            $this->cleanupTemps($tmpFile, $normalTmp, $secondary);

            return false;
        }
        if ($keepOriginal) {
            self::saveOriginal($tmpFile, $folder . $id . '_original.' . $extension, $extension);
        }

        $this->cleanupTemps($tmpFile, $normalTmp, $secondary);

        $row = array(
            'pk_i_id'        => $id,
            's_owner_type'   => $ownerType,
            'i_owner_id'     => $ownerId,
            's_name'         => $sName,
            's_extension'    => $extension,
            's_content_type' => $mime,
            's_path'         => $sPath,
            's_storage'      => 'local',
            'dt_created'     => $now,
            'dt_updated'     => null,
        );

        osc_run_hook('uploaded_resource', $row);

        return $row;
    }

    /**
     * Delete a single resource: its files (all variants, local and/or remote via
     * the storage adapter), its row, and its cached owner list. Mirrors the item
     * delete path (osc_deleteResource): remove local files when nothing has been
     * offloaded, otherwise queue a remote delete job.
     *
     * @param array<string,mixed> $resourceRow a t_resource row
     *
     * @return void
     */
    public function delete(array $resourceRow): void
    {
        if (empty($resourceRow['pk_i_id'])) {
            return;
        }

        StorageJobs::purgeAfterCommit(array($resourceRow));

        (new Resource())->deleteResourcesIds(array((int) $resourceRow['pk_i_id']));
        (new Resource())->invalidateOwnerCache(
            (string) ($resourceRow['s_owner_type'] ?? ''),
            (int) ($resourceRow['i_owner_id'] ?? 0)
        );

        osc_run_hook('delete_resource', $resourceRow);
    }

    /**
     * Delete every resource owned by (ownerType, ownerId): files + rows + queue
     * jobs + cache. This is the app-level cascade a delete hook fires when an
     * owner record (a user, a page, ...) is removed.
     *
     * @param string $ownerType
     * @param int    $ownerId
     *
     * @return void
     */
    public function deleteByOwner(string $ownerType, int $ownerId): void
    {
        if (!Resource::isValidOwnerType($ownerType)) {
            return;
        }

        $rows = (new Resource())->findByOwner($ownerType, $ownerId);
        StorageJobs::purgeAfterCommit($rows);
        foreach ($rows as $row) {
            osc_run_hook('delete_resource', $row);
        }

        // Single row+cache delete for the whole owner, after files are handled.
        (new Resource())->deleteByOwner($ownerType, $ownerId);
    }

    /**
     * Store a new resource for an owner, then drop the ones it had before. When the upload
     * fails, the old resources are kept.
     *
     * @param string              $ownerType
     * @param int                 $ownerId
     * @param string              $tmpFile   consumed, as by upload()
     * @param array<string,mixed> $options   as for upload()
     *
     * @return array<string,mixed>|false the new resource row, or false with nothing changed
     */
    public function replaceOwned(string $ownerType, int $ownerId, string $tmpFile, array $options = array()): array|false
    {
        $old = Resource::isValidOwnerType($ownerType) ? (new Resource())->findByOwner($ownerType, $ownerId) : array();
        $row = $this->upload($ownerType, $ownerId, $tmpFile, $options);
        if ($row === false) {
            return false;
        }
        foreach ($old as $previous) {
            $this->delete($previous);
        }

        return $row;
    }

    /**
     * Remove the stored files of rows already deleted from t_resource. Call it after the
     * delete has committed: local files are unlinked, remote ones queued for removal.
     *
     * @param array<int,array<string,mixed>> $rows t_resource rows
     *
     * @return void
     */
    public function purgeDeleted(array $rows): void
    {
        $owners = array();
        StorageJobs::purgeAfterCommit($rows);
        foreach ($rows as $row) {
            osc_run_hook('delete_resource', $row);
            $owners[($row['s_owner_type'] ?? '') . ':' . ($row['i_owner_id'] ?? 0)] = $row;
        }
        foreach ($owners as $row) {
            (new Resource())->invalidateOwnerCache(
                (string) ($row['s_owner_type'] ?? ''),
                (int) ($row['i_owner_id'] ?? 0)
            );
        }
    }

    /**
     * Best-effort removal of the working temp files produced during an upload.
     *
     * @param string                $tmpFile
     * @param string                $normalTmp
     * @param array<string,string>  $secondary variant suffix => temp path
     *
     * @return void
     */
    private function cleanupTemps(string $tmpFile, string $normalTmp, array $secondary): void
    {
        foreach (array_merge(array($tmpFile, $normalTmp), array_values($secondary)) as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
