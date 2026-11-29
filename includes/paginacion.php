<?php
// =====================================================================
// PAGINACIÓN
// Cálculo de páginas compartido por los listados del panel (admin/) y los
// catálogos públicos (Inventario y Servicios), y botones de los catálogos.
// =====================================================================

// Registros por página en los listados del panel (los catálogos usan 8)
const REGISTROS_POR_PAGINA = 10;

/**
 * Página actual (?pagina=N) ajustada al total de registros.
 */
function calcularPaginacion(int $total, int $porPagina = REGISTROS_POR_PAGINA): array {
    $totalPaginas = max(1, (int)ceil($total / $porPagina));
    $pagina = min(max(1, (int)($_GET['pagina'] ?? 1)), $totalPaginas);
    $offset = ($pagina - 1) * $porPagina;

    return [
        'total'        => $total,
        'porPagina'    => $porPagina,
        'pagina'       => $pagina,
        'totalPaginas' => $totalPaginas,
        'offset'       => $offset,
        'primero'      => $total > 0 ? $offset + 1 : 0,
        'ultimo'       => min($offset + $porPagina, $total),
    ];
}

/**
 * LIMIT/OFFSET de la página actual (enteros calculados aquí, no vienen del usuario).
 */
function limitePagina(array $paginacion): string {
    return ' LIMIT ' . (int)$paginacion['porPagina'] . ' OFFSET ' . (int)$paginacion['offset'];
}

/**
 * Números de página a mostrar: 1 … 4 5 6 … 20
 */
function paginasDelListado(int $actual, int $total): array {
    if ($total <= 7) {
        return range(1, $total);
    }
    $paginas = [1];
    $inicio = max(2, $actual - 1);
    $fin = min($total - 1, $actual + 1);
    if ($inicio > 2) {
        $paginas[] = '…';
    }
    for ($i = $inicio; $i <= $fin; $i++) {
        $paginas[] = $i;
    }
    if ($fin < $total - 1) {
        $paginas[] = '…';
    }
    $paginas[] = $total;
    return $paginas;
}

/**
 * Pie de los catálogos públicos: «Mostrando 1–8 de 14 equipos» y los botones
 * Anterior · 1 2 · Siguiente (diseño de Figma). $url recibe el número de página.
 */
function mostrarPaginacionCatalogo(array $paginacion, string $nombreRegistros, callable $url): void {
    $actual = $paginacion['pagina'];
    $total = $paginacion['totalPaginas'];
    ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mt-4 pt-2">
          <p class="pagination-summary mb-0">
            Mostrando <?= $paginacion['primero'] ?>–<?= $paginacion['ultimo'] ?> de <?= $paginacion['total'] ?> <?= htmlspecialchars($nombreRegistros) ?>
          </p>
          <?php if ($total > 1): ?>
            <nav class="d-flex flex-wrap gap-2" aria-label="Páginas del catálogo">
              <?php if ($actual > 1): ?>
                <a class="pagination-btn text-decoration-none" href="<?= htmlspecialchars($url($actual - 1)) ?>">Anterior</a>
              <?php else: ?>
                <span class="pagination-btn disabled" aria-disabled="true">Anterior</span>
              <?php endif; ?>
              <?php foreach (paginasDelListado($actual, $total) as $numero): ?>
                <?php if ($numero === '…'): ?>
                  <span class="pagination-btn disabled" aria-hidden="true">…</span>
                <?php elseif ($numero === $actual): ?>
                  <span class="pagination-btn active" aria-current="page"><?= $numero ?></span>
                <?php else: ?>
                  <a class="pagination-btn text-decoration-none" href="<?= htmlspecialchars($url($numero)) ?>"><?= $numero ?></a>
                <?php endif; ?>
              <?php endforeach; ?>
              <?php if ($actual < $total): ?>
                <a class="pagination-btn text-decoration-none" href="<?= htmlspecialchars($url($actual + 1)) ?>">Siguiente</a>
              <?php else: ?>
                <span class="pagination-btn disabled" aria-disabled="true">Siguiente</span>
              <?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
    <?php
}
