<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use Error;
use Exception;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\RawData\FilterHelper;
use Smalot\PdfParser\RawData\RawDataParser;

/**
 * The parser of the library with a limit for all streams of a PDF together: it
 * knows one only for each stream, and keeps every one of them in memory.
 */
final class EmbeddedPdfParser extends Parser
{
    public function __construct(Config $config, int $total)
    {
        parent::__construct([], $config);
        $this->rawDataParser = new class($config, $total) extends RawDataParser
        {
            public function __construct(Config $config, int $total)
            {
                parent::__construct([], $config);
                $this->filterHelper = new class($total) extends FilterHelper
                {
                    /** Streams that were too large by themselves; each costs the time to find out. */
                    private int $failed = 0;

                    public function __construct(private int $left) {}

                    public function decodeFilter(string $filter, string $data, int $decodeMemoryLimit = 0): string
                    {
                        try {
                            $decoded = parent::decodeFilter($filter, $data, $decodeMemoryLimit);
                        } catch (Exception $e) {
                            throw ++$this->failed > 20 ? new Error('Too many unreadable streams.') : $e;
                        }
                        $this->left -= strlen($decoded);

                        // The library passes over an exception, but not over an error.
                        return $this->left < 0 ? throw new Error('The streams are too large.') : $decoded;
                    }
                };
            }
        };
    }
}
