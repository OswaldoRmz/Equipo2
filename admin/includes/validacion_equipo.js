// Validación del formulario de equipos (equipo_crear.php y equipo_editar.php).
// Revisa mientras se escribe; el servidor vuelve a validar todo antes de guardar.
(function () {
  const formulario = document.getElementById('formEquipo');
  const datosJson = document.getElementById('datosEquipo');
  if (!formulario || !datosJson) {
    return;
  }

  const datos = JSON.parse(datosJson.textContent);
  const codigo = document.getElementById('codigo');
  const nombre = document.getElementById('nombre');
  const categoria = document.getElementById('id_categoria');
  const nuevaCategoria = document.getElementById('nueva_categoria');
  const marca = document.getElementById('id_marca');
  const nuevaMarca = document.getElementById('nueva_marca');

  // Mismo patrón que el atributo pattern del campo (y que el servidor y la base de datos)
  const patronCodigo = new RegExp('^(?:' + codigo.getAttribute('pattern') + ')$');
  const patronNombre = /^[\p{L}\p{N}][\p{L}\p{N} .&'+\/()-]*$/u;

  // Igual que en PHP: sin espacios sobrantes y en MAYÚSCULAS
  const normalizar = texto => texto.trim().replace(/\s+/g, ' ').toUpperCase();
  // Para comparar como MySQL (utf8mb4_spanish_ci): sin distinguir mayúsculas ni acentos, pero Ñ ≠ N
  const clave = texto => normalizar(texto).replace(/Ñ/g, '\u0001').normalize('NFD')
    .replace(/[̀-ͯ]/g, '').replace(/\u0001/g, 'Ñ');

  const registradas = {
    marca: new Map(datos.marcas.map(n => [clave(n), n])),
    categoría: new Map(datos.categorias.map(n => [clave(n), n])),
  };

  function errorCodigo() {
    const valor = codigo.value.trim().toUpperCase();
    if (valor === '') {
      return 'Ingresa el código del equipo.';
    }
    if (!patronCodigo.test(valor)) {
      return 'El código «' + valor + '» no es válido. Usa el formato EQ- seguido de 3 números, por ejemplo ' + datos.siguienteCodigo + '.';
    }
    if (valor !== datos.codigoActual && datos.codigos.includes(valor)) {
      return 'Ya existe un equipo registrado con el código ' + valor + '.';
    }
    return '';
  }

  function errorNuevo(campo, catalogo, largoMaximo) {
    const valor = normalizar(campo.value);
    if (valor === '') {
      return '';
    }
    if (valor.length < 2 || valor.length > largoMaximo) {
      return 'El nombre de la ' + catalogo + ' debe tener entre 2 y ' + largoMaximo + ' caracteres.';
    }
    if (!patronNombre.test(valor)) {
      return 'El nombre de la ' + catalogo + " solo puede llevar letras, números, espacios y los signos . & ' + / ( ) -";
    }
    const existente = registradas[catalogo].get(clave(valor));
    if (existente) {
      const lista = catalogo === 'marca' ? 'Marca existente' : 'Categoría existente';
      return 'La ' + catalogo + ' «' + existente + '» ya está registrada. Selecciónala en la lista «' + lista + '».';
    }
    return '';
  }

  // Si se escribe una nueva, la lista se desactiva (no se envía) para que quede claro cuál se usará
  function sincronizarLista(lista, nuevo) {
    const escribiendo = nuevo.value.trim() !== '';
    lista.disabled = escribiendo;
    const vista = document.getElementById('vista-' + nuevo.id);
    const valor = normalizar(nuevo.value);
    vista.textContent = escribiendo ? 'Se guardará como: ' + valor : '';
  }

  const reglas = [
    [codigo, errorCodigo],
    [nombre, () => nombre.value.trim() === '' ? 'Ingresa el nombre del equipo.' : ''],
    [nuevaCategoria, () => errorNuevo(nuevaCategoria, 'categoría', datos.largoCategoria)],
    [categoria, () => (categoria.value === '' || categoria.value === '0') && nuevaCategoria.value.trim() === ''
      ? 'Selecciona una categoría o escribe una nueva.' : ''],
    [nuevaMarca, () => errorNuevo(nuevaMarca, 'marca', datos.largoMarca)],
    [marca, () => (marca.value === '' || marca.value === '0') && nuevaMarca.value.trim() === ''
      ? 'Selecciona una marca o escribe una nueva.' : ''],
  ];

  function feedbackDe(campo) {
    const ids = { codigo: 'codigo', nombre: 'nombre', id_categoria: 'categoria', id_marca: 'marca' };
    return document.getElementById('feedback-' + (ids[campo.id] || campo.id));
  }

  function validar(campo, regla) {
    const mensaje = campo.disabled ? '' : regla();
    campo.classList.toggle('is-invalid', mensaje !== '');
    const feedback = feedbackDe(campo);
    if (feedback) {
      feedback.textContent = mensaje;
    }
    return mensaje === '';
  }

  reglas.forEach(([campo, regla]) => {
    const evento = campo.tagName === 'SELECT' ? 'change' : 'input';
    campo.addEventListener(evento, () => {
      if (campo === codigo) {
        const posicion = codigo.selectionStart;
        codigo.value = codigo.value.toUpperCase();
        codigo.setSelectionRange(posicion, posicion);
      }
      if (campo === nuevaCategoria) {
        sincronizarLista(categoria, nuevaCategoria);
        validar(categoria, reglas[3][1]);
      }
      if (campo === nuevaMarca) {
        sincronizarLista(marca, nuevaMarca);
        validar(marca, reglas[5][1]);
      }
      if (campo.dataset.tocado) {
        validar(campo, regla);
      }
    });
    campo.addEventListener('blur', () => {
      if (campo.value.trim() !== '' || campo.dataset.tocado) {
        campo.dataset.tocado = '1';
        validar(campo, regla);
      }
    });
  });

  // Estado inicial (por ejemplo, al volver con un error del servidor)
  sincronizarLista(categoria, nuevaCategoria);
  sincronizarLista(marca, nuevaMarca);

  formulario.addEventListener('submit', function (evento) {
    let primeroInvalido = null;
    reglas.forEach(([campo, regla]) => {
      campo.dataset.tocado = '1';
      if (!validar(campo, regla) && !primeroInvalido) {
        primeroInvalido = campo;
      }
    });
    if (primeroInvalido) {
      evento.preventDefault();
      primeroInvalido.focus();
    }
  });
})();
