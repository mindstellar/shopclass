<?php

declare(strict_types=1);

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\listing;

use mindstellar\image\ImageSizes;
use mindstellar\storage\StorageJobs;
use mindstellar\storage\StorageManager;

/**
 * Rebuilds listing photos in the background, one job per photo, when the sizes they are cut at change.
 *
 * @package mindstellar\listing
 */
final class PhotoRebuild
{
    /** The job type that rebuilds one photo. */
    public const JOB = 'storage.regenerate';

    /**
     * The settings that decide which files a photo has: the three sizes, own shape and keeping originals.
     *
     * @return array<string,string>
     */
    public static function settings(): array
    {
        return ImageSizes::current() + array(
            'aspect'   => osc_force_aspect_image() ? '1' : '',
            'original' => osc_keep_original_image() ? '1' : '',
        );
    }

    /**
     * When the settings differ from $before, forget each photo's recorded size and queue a rebuild.
     * Until its job runs a photo shows one file with no srcset, so no size is claimed it lacks.
     *
     * @param array<string,string> $before settings() taken before the change
     *
     * @return int photos queued
     */
    public static function afterSizeChange(array $before): int
    {
        $now      = self::settings();
        $keptNow  = $now['original'] !== '' && ($before['original'] ?? '') === '';
        $unchanged = array_diff_key($now, array('original' => 1)) == array_diff_key($before, array('original' => 1));
        if ($unchanged && !$keptNow) {
            return 0;
        }
        \ItemResource::getInstance()->forgetSizes();

        return self::queueAll();
    }

    /**
     * Queue a rebuild job for every listing photo; a photo already waiting is queued once.
     *
     * @param string|null $storage the adapter id; null takes the remote adapter, else local
     *
     * @return int photos queued
     */
    public static function queueAll(?string $storage = null): int
    {
        if ($storage === null) {
            $remote  = StorageManager::getInstance()->remote();
            $storage = $remote === null ? 'local' : $remote->getId();
        }
        $manager = \ItemResource::getInstance();
        $batch   = 500;
        $offset  = 0;
        $count   = 0;
        do {
            $ids    = $manager->getResourceIdsBatch($offset, $batch);
            $count += StorageJobs::enqueueEach(
                'regenerate',
                $storage,
                array_map(static fn (int $id): array => array('pk_i_id' => $id, 's_storage' => $storage), $ids)
            );
            $offset += $batch;
        } while (count($ids) === $batch);

        return $count;
    }

    /**
     * Photo rebuilds still waiting or running.
     */
    public static function waiting(): int
    {
        $stats = osc_job_stats(self::JOB);

        return $stats['pending'] + $stats['running'];
    }

    /**
     * Listing photos whose size is not recorded yet, so they show one file with no srcset.
     */
    public static function unsized(): int
    {
        return \ItemResource::getInstance()->countUnsized();
    }
}
