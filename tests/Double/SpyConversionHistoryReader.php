<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Application\History\ConversionHistoryFilter;
use App\Application\History\ConversionHistoryReader;
use App\Application\History\ConversionHistorySlice;

/**
 * Lecteur de l'historique pour les tests du handler : rend la tranche fournie et retient chaque
 * lecture demandée (filtre, décalage, limite). Filtrer, trier et compter relèvent de l'adaptateur,
 * vérifié sur PostgreSQL (DbalConversionHistoryReaderTest).
 */
final class SpyConversionHistoryReader implements ConversionHistoryReader
{
    /** @var list<array{filter: ConversionHistoryFilter, offset: int, limit: int}> */
    public array $reads = [];

    public function __construct(
        private readonly ConversionHistorySlice $slice = new ConversionHistorySlice([], 0),
    ) {}

    public function read(ConversionHistoryFilter $filter, int $offset, int $limit): ConversionHistorySlice
    {
        $this->reads[] = ['filter' => $filter, 'offset' => $offset, 'limit' => $limit];

        return $this->slice;
    }
}
