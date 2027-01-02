<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\location;

/**
 * A pack arrives in region order. Store sorted blocks of source IDs beside it so
 * each pruning request can seek straight to its range, even with sparse IDs.
 * A 12-byte header holds three big-endian uint32s (file size, byte offset, ID count).
 * Each block holds signed native-endian 32-bit IDs. Only the last block can be short.
 */
final class LocationNameIndex
{
    private const BLOCK = 8192;

    /** Three unsigned integers: source length, bytes indexed, count of signed 32-bit IDs. */
    private const HEADER = 12;

    /** @var resource */
    private $handle;
    private int $count = 0;

    public function __construct(private readonly string $path)
    {
        $handle = @fopen($path . '.ids', 'c+b');
        if ($handle === false) {
            throw new \RuntimeException('could not open the place name index');
        }
        $this->handle = $handle;
    }

    /**
     * Skip blank lines and future place types in both passes. A damaged row must
     * stop withdrawals because it may identify a place still in the catalog.
     *
     * @return array{type:'country'|'region'|'settlement',id:int,...}|null
     */
    public static function decode(string $line, bool $pruning = false): ?array
    {
        if (trim($line) === '') {
            return null;
        }
        $row = json_decode($line, true);
        if (!is_string($row['type'] ?? null)) {
            if ($pruning) {
                throw new \RuntimeException('invalid place name row');
            }

            return null;
        }
        if (!in_array($row['type'], ['country', 'region', 'settlement'], true)) {
            return null;
        }
        $id = $row['id'] ?? null;
        if ((!is_int($id) && !is_string($id)) || filter_var($id, FILTER_VALIDATE_INT) === false || $id < 1 || $id > 2147483647) {
            if ($pruning) {
                throw new \RuntimeException('invalid place source ID');
            }

            return null;
        }
        $row['id'] = (int) $id;

        return $row;
    }

    /** Read at least one batch. No withdrawals until every row has been indexed. */
    public function ready(?float $deadline): bool
    {
        $source = @fopen($this->path, 'rb');
        if ($source === false) {
            throw new \RuntimeException('could not read the downloaded names file');
        }
        try {
            $length = fstat($source)['size'] ?? null;
            $size = fstat($this->handle)['size'] ?? null;
            if ($length === null || $size === null || $length > 0xffffffff) {
                throw new \RuntimeException('invalid place name file size');
            }
            $offset = 0;
            if ($size > 0) {
                $saved = unpack('Nlength/Noffset/Ncount', $this->read(0, self::HEADER));
                if ($saved['length'] !== $length || self::HEADER + 4 * $saved['count'] !== $size || $saved['offset'] > $length) {
                    throw new \RuntimeException('inconsistent place name index');
                }
                $this->count = $saved['count'];
                $offset = $saved['offset'];
                if ($offset === $length) {
                    return true;
                }
            }
            // A batch of lines can yield fewer than a block of IDs. Re-sort that
            // tail with the next IDs so each binary search still sees a sorted block.
            $tail = $this->count % self::BLOCK;
            $this->count -= $tail;
            $position = self::HEADER + 4 * $this->count;
            $ids = $tail === 0 ? [] : array_values(unpack('l*', $this->read($position, 4 * $tail)));
            if (fseek($source, $offset) !== 0 || fseek($this->handle, $position) !== 0) {
                throw new \RuntimeException('could not resume the place name index');
            }
            do {
                $lines = 0;
                while ($lines < self::BLOCK && count($ids) < self::BLOCK && ($line = fgets($source)) !== false) {
                    $lines++;
                    $row = self::decode($line, true);
                    if ($row === null) {
                        continue;
                    }
                    $ids[] = match ($row['type']) {
                        'country' => 0,
                        'region' => -$row['id'],
                        'settlement' => $row['id'],
                    };
                }
                $offset = ftell($source);
                if ($offset === false || $offset > $length || ($offset < $length && $lines < self::BLOCK && count($ids) < self::BLOCK)) {
                    throw new \RuntimeException('incomplete downloaded names file');
                }
                $stop = $offset === $length || ($deadline !== null && microtime(true) >= $deadline);
                if (!$stop && count($ids) < self::BLOCK) {
                    continue;
                }
                sort($ids, SORT_NUMERIC);
                if ($ids !== [] && fwrite($this->handle, pack('l*', ...$ids)) !== 4 * count($ids)) {
                    throw new \RuntimeException('could not write the place name index');
                }
                $this->count += count($ids);
                $ids = [];
            } while (!$stop);

            if ($offset === $length && $length > 0 && $this->count === 0) {
                throw new \RuntimeException('no supported place name rows');
            }
            $header = pack('NNN', $length, $offset, $this->count);
            if (!rewind($this->handle) || fwrite($this->handle, $header) !== self::HEADER || !fflush($this->handle)) {
                throw new \RuntimeException('could not save the place name index');
            }

            return $offset === $length && ($deadline === null || microtime(true) < $deadline);
        } finally {
            fclose($source);
        }
    }

    /**
     * Country is zero, regions are negative, cities positive.
     *
     * @param array<int,int> $sources local IDs mapped to signed source IDs
     *
     * @return int[] local IDs missing from the file
     */
    public function missing(array $sources): array
    {
        if ($sources === []) {
            return [];
        }
        $wanted = array_flip($sources);
        $first = min($sources);
        $last = max($sources);
        for ($start = 0; $start < $this->count && $wanted !== []; $start += self::BLOCK) {
            $end = min($this->count, $start + self::BLOCK);
            // Find the first ID in range, then read only until we pass the last.
            $low = $start;
            $high = $end;
            while ($low < $high) {
                $mid = intdiv($low + $high, 2);
                if (unpack('l', $this->read(self::HEADER + 4 * $mid, 4))[1] < $first) {
                    $low = $mid + 1;
                } else {
                    $high = $mid;
                }
            }
            for ($at = $low; $at < $end; $at += 256) {
                $bytes = $this->read(self::HEADER + 4 * $at, 4 * min(256, $end - $at));
                foreach (unpack('l*', $bytes) as $id) {
                    if ($id > $last) {
                        break 2;
                    }
                    unset($wanted[$id]);
                }
            }
        }

        return array_keys(array_filter($sources, static fn (int $id): bool => isset($wanted[$id])));
    }

    private function read(int $offset, int $size): string
    {
        if (fseek($this->handle, $offset) !== 0 || ($data = fread($this->handle, $size)) === false || strlen($data) !== $size) {
            throw new \RuntimeException('incomplete place name index');
        }

        return $data;
    }

    /** Keep the index only while this job still has batches to run. */
    public function close(bool $keep): void
    {
        fclose($this->handle);
        if (!$keep) {
            @unlink($this->path . '.ids');
        }
    }
}
