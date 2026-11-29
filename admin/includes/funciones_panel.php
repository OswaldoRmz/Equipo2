<?php
// =====================================================================
// Funciones compartidas por las páginas del panel de administración.
//   1. Inventario: código de equipo, marcas y categorías.
//   2. Listados: filtro por fechas y paginación.
// Se incluye con: require_once __DIR__ . '/includes/funciones_panel.php';
// =====================================================================

// Cálculo de páginas (compartido con los catálogos públicos)
require_once __DIR__ . '/../../includes/paginacion.php';

// ---------------------------------------------------------------------
// 1. INVENTARIO
// ---------------------------------------------------------------------

/**
 * Formato del código de inventario que ya usa el sistema: EQ- y 3 números (EQ-001 … EQ-999).
 * Después de EQ-999 sigue con 4 o más cifras sin ceros a la izquierda (EQ-1000).
 * Es la misma expresión del atributo pattern del formulario y del CHECK de la base de datos.
 */
const PATRON_CODIGO_EQUIPO = 'EQ-([0-9]{3}|[1-9][0-9]{3,})';
const MENSAJE_CODIGO_EQUIPO = 'Usa el formato EQ- seguido de 3 números, por ejemplo EQ-006.';

// Largo máximo de los nombres según la base de datos (marca.nombre y categoria.nombre)
const LARGO_MAXIMO_MARCA = 100;
const LARGO_MAXIMO_CATEGORIA = 50;

function codigoEquipoValido(string $codigo): bool {
    return preg_match('/^' . PATRON_CODIGO_EQUIPO . '$/', $codigo) === 1;
}

/**
 * Siguiente código libre después del número más alto registrado (EQ-005 → EQ-006).
 */
function siguienteCodigoEquipo(PDO $pdo): string {
    $mayor = 0;
    foreach ($pdo->query("SELECT codigo FROM equipo WHERE codigo LIKE 'EQ-%'")->fetchAll(PDO::FETCH_COLUMN) as $codigo) {
        if (codigoEquipoValido($codigo)) {
            $mayor = max($mayor, (int)substr($codigo, 3));
        }
    }
    return 'EQ-' . str_pad((string)($mayor + 1), 3, '0', STR_PAD_LEFT);
}

/**
 * Nombre de marca o categoría tal como se guarda: sin espacios sobrantes y en MAYÚSCULAS ("  deLL " → "DELL").
 */
function normalizarNombreCatalogo(string $nombre): string {
    $nombre = preg_replace('/\s+/u', ' ', trim($nombre)) ?? '';
    return mb_strtoupper($nombre, 'UTF-8');
}

/**
 * Revisa el formato del nombre ya normalizado. Devuelve el mensaje de error o '' si es válido.
 */
function errorNombreCatalogo(string $nombre, int $largoMaximo, string $etiqueta): string {
    $largo = mb_strlen($nombre, 'UTF-8');
    if ($largo < 2 || $largo > $largoMaximo) {
        return "El nombre de la $etiqueta debe tener entre 2 y $largoMaximo caracteres.";
    }
    if (!preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} .&'+\\/()-]*$/u", $nombre)) {
        return "El nombre de la $etiqueta solo puede llevar letras, números, espacios y los signos . & ' + / ( ) -";
    }
    return '';
}

/**
 * Busca una marca sin distinguir mayúsculas y minúsculas. Devuelve su nombre registrado o null.
 * $excluirId deja fuera a la marca que se está editando.
 */
function marcaRegistrada(PDO $pdo, string $nombre, int $excluirId = 0): ?string {
    $stmt = $pdo->prepare("SELECT nombre FROM marca WHERE UPPER(nombre) = UPPER(?) AND id_marca <> ? LIMIT 1");
    $stmt->execute([$nombre, $excluirId]);
    $encontrada = $stmt->fetchColumn();
    return $encontrada === false ? null : $encontrada;
}

/**
 * Busca una categoría del mismo tipo (Equipo o Servicio) sin distinguir mayúsculas y minúsculas.
 * $excluirId deja fuera a la categoría que se está editando.
 */
function categoriaRegistrada(PDO $pdo, string $nombre, string $tipo, int $excluirId = 0): ?string {
    $stmt = $pdo->prepare("SELECT nombre FROM categoria WHERE UPPER(nombre) = UPPER(?) AND tipo = ? AND id_categoria <> ? LIMIT 1");
    $stmt->execute([$nombre, $tipo, $excluirId]);
    $encontrada = $stmt->fetchColumn();
    return $encontrada === false ? null : $encontrada;
}

/**
 * Valida el nombre nuevo de una marca o categoría y que no exista ya. Devuelve el error o ''.
 * $tipo solo aplica a categorías. Al editar, $excluirId es el registro que se modifica.
 * $desdeEquipo agrega la sugerencia de elegirla en la lista del formulario de equipos.
 */
function errorNuevoNombreCatalogo(PDO $pdo, string $nombre, string $catalogo, string $tipo = 'Equipo', int $excluirId = 0, bool $desdeEquipo = true): string {
    $esMarca = $catalogo === 'marca';
    $error = errorNombreCatalogo($nombre, $esMarca ? LARGO_MAXIMO_MARCA : LARGO_MAXIMO_CATEGORIA, $catalogo);
    if ($error !== '') {
        return $error;
    }
    $existente = $esMarca ? marcaRegistrada($pdo, $nombre, $excluirId) : categoriaRegistrada($pdo, $nombre, $tipo, $excluirId);
    if ($existente === null) {
        return '';
    }
    $mensaje = $esMarca ? "La marca «{$existente}» ya está registrada." : "La categoría «{$existente}» ya está registrada.";
    if ($desdeEquipo) {
        $mensaje .= $esMarca ? ' Selecciónala en la lista «Marca existente».' : ' Selecciónala en la lista «Categoría existente».';
    }
    return $mensaje;
}

/**
 * Nombres registrados en MAYÚSCULAS, para revisar duplicados desde el formulario mientras se escribe.
 */
function nombresCatalogo(array $filas): array {
    return array_values(array_map(fn($fila) => mb_strtoupper($fila['nombre'], 'UTF-8'), $filas));
}

/**
 * Registra una marca nueva (el nombre ya viene validado y en MAYÚSCULAS) y devuelve su id.
 */
function registrarMarca(PDO $pdo, string $nombre): int {
    $pdo->prepare("INSERT INTO marca (nombre) VALUES (?)")->execute([$nombre]);
    return (int)$pdo->lastInsertId();
}

/**
 * Registra una categoría nueva del tipo indicado y devuelve su id.
 */
function registrarCategoria(PDO $pdo, string $nombre, string $tipo): int {
    $pdo->prepare("INSERT INTO categoria (nombre, tipo) VALUES (?, ?)")->execute([$nombre, $tipo]);
    return (int)$pdo->lastInsertId();
}

/**
 * Comprueba que el id elegido en la lista exista (y, para categorías, que sea de equipos).
 */
function marcaExiste(PDO $pdo, int $idMarca): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM marca WHERE id_marca = ?");
    $stmt->execute([$idMarca]);
    return (int)$stmt->fetchColumn() > 0;
}

function categoriaDeEquipoExiste(PDO $pdo, int $idCategoria): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM categoria WHERE id_categoria = ? AND tipo = 'Equipo'");
    $stmt->execute([$idCategoria]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Datos que usa admin/includes/validacion_equipo.js para validar mientras se escribe.
 */
function datosValidacionEquipo(PDO $pdo, array $marcas, array $categorias, string $codigoActual = ''): string {
    return json_encode([
        'codigos'         => array_map('strtoupper', $pdo->query("SELECT codigo FROM equipo")->fetchAll(PDO::FETCH_COLUMN)),
        'codigoActual'    => strtoupper($codigoActual),
        'siguienteCodigo' => siguienteCodigoEquipo($pdo),
        'marcas'          => nombresCatalogo($marcas),
        'categorias'      => nombresCatalogo($categorias),
        'largoMarca'      => LARGO_MAXIMO_MARCA,
        'largoCategoria'  => LARGO_MAXIMO_CATEGORIA,
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
}

/**
 * true si la base de datos rechazó el registro por un valor repetido o inválido (índice único o CHECK).
 */
function esErrorDeIntegridad(PDOException $e): bool {
    return $e->getCode() === '23000';
}

// ---------------------------------------------------------------------
// 2. LISTADOS: FILTRO POR FECHAS Y PAGINACIÓN
// ---------------------------------------------------------------------

/**
 * Lee ?desde=AAAA-MM-DD&hasta=AAAA-MM-DD y los valida.
 * Si hay un error, el periodo no se aplica y el mensaje se muestra arriba de la tabla.
 */
function leerFiltroFechas(): array {
    $textoDesde = trim($_GET['desde'] ?? '');
    $textoHasta = trim($_GET['hasta'] ?? '');
    $desde = fechaValida($textoDesde);
    $hasta = fechaValida($textoHasta);

    $error = '';
    if (($textoDesde !== '' && $desde === '') || ($textoHasta !== '' && $hasta === '')) {
        $error = 'Escribe las fechas con el formato día/mes/año.';
    } elseif ($desde !== '' && $hasta !== '' && $desde > $hasta) {
        $error = 'La fecha inicial no puede ser posterior a la fecha final.';
    }

    return [
        'desde'  => $textoDesde,
        'hasta'  => $textoHasta,
        'error'  => $error,
        'activo' => $error === '' && ($desde !== '' || $hasta !== ''),
    ];
}

function fechaValida(string $valor): string {
    $fecha = DateTime::createFromFormat('!Y-m-d', $valor);
    return ($fecha && $fecha->format('Y-m-d') === $valor) ? $valor : '';
}

/**
 * Agrega la condición del periodo a la consulta. La fecha final incluye todo ese día.
 */
function agregarCondicionFechas(string $columna, array $filtro, array &$condiciones, array &$params): void {
    if (!$filtro['activo']) {
        return;
    }
    if ($filtro['desde'] !== '') {
        $condiciones[] = "$columna >= ?";
        $params[] = $filtro['desde'] . ' 00:00:00';
    }
    if ($filtro['hasta'] !== '') {
        $condiciones[] = "$columna < ?";
        $params[] = (new DateTime($filtro['hasta']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    }
}

/**
 * URL de la página actual conservando sus filtros. Con null se quita un parámetro.
 * Nunca arrastra los avisos (?msg= / ?err=) de una acción anterior.
 */
function urlListado(array $cambios = []): string {
    $params = array_merge($_GET, $cambios);
    unset($params['msg'], $params['err']);
    $params = array_filter($params, fn($valor) => $valor !== null && $valor !== '');
    if (($params['pagina'] ?? null) == 1) {
        unset($params['pagina']);
    }
    $archivo = basename($_SERVER['PHP_SELF']);
    return $archivo . ($params ? '?' . http_build_query($params) : '');
}

/**
 * Pie de la tabla: «Mostrando 1–10 de 50 préstamos» y los botones de página.
 */
function mostrarPaginacion(array $paginacion, string $nombreRegistros): void {
    if ($paginacion['total'] === 0) {
        return;
    }
    $actual = $paginacion['pagina'];
    $total = $paginacion['totalPaginas'];
    ?>
    <div class="pagination-bar d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
      <span class="pagination-info">
        Mostrando <?= $paginacion['primero'] ?>–<?= $paginacion['ultimo'] ?> de <?= $paginacion['total'] ?> <?= htmlspecialchars($nombreRegistros) ?>
      </span>
      <?php if ($total > 1): ?>
        <nav aria-label="Páginas del listado">
          <ul class="pagination admin-pagination mb-0">
            <li class="page-item <?= $actual === 1 ? 'disabled' : '' ?>">
              <a class="page-link" href="<?= htmlspecialchars(urlListado(['pagina' => $actual - 1])) ?>" <?= $actual === 1 ? 'tabindex="-1" aria-disabled="true"' : '' ?>>
                <i class="bi bi-chevron-left"></i><span class="d-none d-sm-inline ms-1">Anterior</span>
              </a>
            </li>
            <?php foreach (paginasDelListado($actual, $total) as $numero): ?>
              <?php if ($numero === '…'): ?>
                <li class="page-item disabled"><span class="page-link">…</span></li>
              <?php else: ?>
                <li class="page-item <?= $numero === $actual ? 'active' : '' ?>">
                  <a class="page-link" href="<?= htmlspecialchars(urlListado(['pagina' => $numero])) ?>" <?= $numero === $actual ? 'aria-current="page"' : '' ?>><?= $numero ?></a>
                </li>
              <?php endif; ?>
            <?php endforeach; ?>
            <li class="page-item <?= $actual === $total ? 'disabled' : '' ?>">
              <a class="page-link" href="<?= htmlspecialchars(urlListado(['pagina' => $actual + 1])) ?>" <?= $actual === $total ? 'tabindex="-1" aria-disabled="true"' : '' ?>>
                <span class="d-none d-sm-inline me-1">Siguiente</span><i class="bi bi-chevron-right"></i>
              </a>
            </li>
          </ul>
        </nav>
      <?php endif; ?>
    </div>
    <?php
}

/**
 * Fila con «Desde» y «Hasta». Sus campos pertenecen al formulario de búsqueda de la página
 * (atributo form), así un solo envío aplica búsqueda y periodo y regresa a la página 1.
 */
function mostrarFiltroFechas(array $filtro, string $idFormulario, string $etiqueta, bool $hayFiltros): void {
    $limpiar = urlListado(['buscar' => null, 'desde' => null, 'hasta' => null, 'pagina' => null]);
    ?>
    <div class="date-filter-bar d-flex flex-wrap align-items-start gap-2 mb-3">
      <span class="date-filter-title"><i class="bi bi-calendar3 me-1"></i><?= htmlspecialchars($etiqueta) ?></span>
      <div class="date-filter-field">
        <label for="filtroDesde" class="visually-hidden">Fecha inicial</label>
        <div class="input-group input-group-sm">
          <span class="input-group-text">Desde</span>
          <input type="date" id="filtroDesde" name="desde" form="<?= $idFormulario ?>"
                 class="form-control <?= $filtro['error'] !== '' ? 'is-invalid' : '' ?>"
                 value="<?= htmlspecialchars($filtro['desde']) ?>"
                 <?= fechaValida($filtro['hasta']) !== '' ? 'max="' . htmlspecialchars($filtro['hasta']) . '"' : '' ?> />
        </div>
      </div>
      <div class="date-filter-field">
        <label for="filtroHasta" class="visually-hidden">Fecha final</label>
        <div class="input-group input-group-sm has-validation">
          <span class="input-group-text">Hasta</span>
          <input type="date" id="filtroHasta" name="hasta" form="<?= $idFormulario ?>"
                 class="form-control <?= $filtro['error'] !== '' ? 'is-invalid' : '' ?>"
                 value="<?= htmlspecialchars($filtro['hasta']) ?>"
                 <?= fechaValida($filtro['desde']) !== '' ? 'min="' . htmlspecialchars($filtro['desde']) . '"' : '' ?>
                 aria-describedby="filtroFechasError" />
          <div id="filtroFechasError" class="invalid-feedback"><?= htmlspecialchars($filtro['error']) ?></div>
        </div>
      </div>
      <button type="submit" form="<?= $idFormulario ?>" class="btn-admin-outline btn-sm">Aplicar fechas</button>
      <?php if ($hayFiltros): ?>
        <a href="<?= htmlspecialchars($limpiar) ?>" class="btn-admin-outline btn-sm" id="limpiarFiltros">
          <i class="bi bi-x-lg"></i> Limpiar filtros
        </a>
      <?php endif; ?>
    </div>
    <script>
      // La fecha inicial no puede ser posterior a la final (también se valida en el servidor)
      (function () {
        const formulario = document.getElementById('<?= $idFormulario ?>');
        const desde = document.getElementById('filtroDesde');
        const hasta = document.getElementById('filtroHasta');
        const error = document.getElementById('filtroFechasError');

        function revisar() {
          desde.max = hasta.value || '';
          hasta.min = desde.value || '';
          const invalido = desde.value && hasta.value && desde.value > hasta.value;
          [desde, hasta].forEach(campo => campo.classList.toggle('is-invalid', !!invalido));
          if (invalido) {
            error.textContent = 'La fecha inicial no puede ser posterior a la fecha final.';
          }
          return !invalido;
        }

        [desde, hasta].forEach(campo => campo.addEventListener('change', revisar));
        formulario.addEventListener('submit', function (evento) {
          if (!revisar()) {
            evento.preventDefault();
            hasta.focus();
          }
        });
      })();
    </script>
    <?php
}
