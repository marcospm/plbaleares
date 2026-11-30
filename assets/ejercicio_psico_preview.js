/*
 * Vista previa del lote psicotécnico, con las mismas fichas que el examen semanal.
 * El textarea oculto es el bloque que se publica.
 */
(function () {
    var ORDEN = ['TIPO', 'PREGUNTA', 'FIGURA', 'A', 'B', 'C', 'D', 'CORRECTA', 'SOLUCION'];
    var iniciados = new WeakSet();

    function iniciar() {
        var root = document.getElementById('ejercicios-preview-root');
        if (!root || iniciados.has(root)) {
            return;
        }
        iniciados.add(root);

        var resumen = root.querySelector('[data-preview="resumen"]');
        var indice = root.querySelector('[data-preview="indice"]');
        var lista = root.querySelector('[data-preview="lista"]');
        var fuente = root.querySelector('textarea[name="bloque"]');
        var form = root.closest('form');
        if (!resumen || !indice || !lista || !fuente) {
            return;
        }

        var tipos = {};
        try {
            tipos = JSON.parse(root.getAttribute('data-tipos') || '{}');
        } catch (error) {
            tipos = {};
        }
        var tipoDefecto = root.getAttribute('data-tipo-defecto') || '';
        var avisosServidor = {};
        try {
            JSON.parse(root.getAttribute('data-omitidas') || '[]').forEach(function (texto) {
                var coincidencia = /^Bloque\s+(\d+)\s*:\s*(.*)$/i.exec(String(texto).trim());
                if (!coincidencia) {
                    return;
                }
                var numero = coincidencia[1];
                avisosServidor[numero] = avisosServidor[numero] || [];
                avisosServidor[numero].push(coincidencia[2] || String(texto));
            });
        } catch (error) {
            avisosServidor = {};
        }

        var piezas = [];
        var editando = null;
        var baseCampos = null;
        var editadas = new Set();

        function el(tag, clase, texto) {
            var nodo = document.createElement(tag);
            if (clase) {
                nodo.className = clase;
            }
            if (texto != null) {
                nodo.textContent = texto;
            }
            return nodo;
        }

        function canon(texto) {
            return String(texto || '').trim().toLowerCase()
                .replace(/[áàä]/g, 'a').replace(/[éèë]/g, 'e').replace(/[íìï]/g, 'i')
                .replace(/[óòö]/g, 'o').replace(/[úùü]/g, 'u').replace(/ñ/g, 'n')
                .replace(/^\d+\s*[.)-]\s*/, '')
                .replace(/\s+/g, ' ');
        }

        function resolverTipo(texto) {
            var buscado = canon(texto);
            if (!buscado) {
                return '';
            }
            var clave = '';
            Object.keys(tipos).forEach(function (candidata) {
                if (clave) {
                    return;
                }
                if (canon(candidata) === buscado || canon(tipos[candidata]) === buscado) {
                    clave = candidata;
                }
            });
            return clave;
        }

        function normalizarCorrecta(valor) {
            var coincidencia = /^([ABCD])\b/i.exec(String(valor || '').trim());
            return coincidencia ? coincidencia[1].toUpperCase() : '';
        }

        function leerCampos(trozo) {
            var campos = {};
            var actual = null;
            var tiene = false;
            trozo.split('\n').forEach(function (linea) {
                var limpia = linea.trim();
                if (limpia === '' || limpia.indexOf('```') === 0) {
                    return;
                }
                var coincidencia = /^(?:[\s>#`*_-]*)(TIPO|PREGUNTA|FIGURA|A|B|C|D|CORRECTA|SOLUCION|EXPLICACION)(?:[*_`]*)\s*[:)]\s*(.*)$/i.exec(limpia);
                if (coincidencia) {
                    tiene = true;
                    actual = coincidencia[1].toUpperCase();
                    if (actual === 'EXPLICACION') {
                        actual = 'SOLUCION';
                    }
                    if (actual === 'PREGUNTA' && Object.prototype.hasOwnProperty.call(campos, 'PREGUNTA')) {
                        campos.__duplicada = '1';
                    }
                    campos[actual] = String(coincidencia[2] || '').trim();
                    return;
                }
                if (actual !== null && limpia !== '') {
                    campos[actual] = String(campos[actual] || '').trim() + '\n' + limpia;
                }
            });
            return tiene ? campos : null;
        }

        function parsear(texto) {
            var normalizado = String(texto || '').replace(/\r\n/g, '\n').replace(/\r/g, '\n').trim();
            if (normalizado === '') {
                return [];
            }
            var resultado = [];
            var numero = 0;
            var tipoAnterior = resolverTipo(tipoDefecto);
            normalizado.split(/^\s*---\s*$/m).forEach(function (trozo) {
                var raw = trozo.trim();
                if (raw === '' || /^```[\w-]*$/.test(raw)) {
                    return;
                }
                var campos = leerCampos(raw);
                if (!campos) {
                    resultado.push({ tipo: 'nota', raw: raw, numero: null, campos: null });
                    return;
                }
                numero += 1;
                var tipo = String(campos.TIPO || '').trim() === '' ? tipoAnterior : resolverTipo(campos.TIPO);
                if (tipo) {
                    tipoAnterior = tipo;
                    campos.TIPO = tipo;
                }
                resultado.push({ tipo: 'ejercicio', raw: raw, numero: numero, campos: campos });
            });
            return resultado;
        }

        function formatear(campos) {
            var lineas = [];
            ORDEN.forEach(function (clave) {
                if (clave === 'FIGURA' && !String(campos.FIGURA || '').trim()) {
                    return;
                }
                if (!Object.prototype.hasOwnProperty.call(campos, clave) && clave !== 'FIGURA') {
                    lineas.push(clave + ': ');
                    return;
                }
                if (!Object.prototype.hasOwnProperty.call(campos, clave)) {
                    return;
                }
                lineas.push(clave + ': ' + String(campos[clave] == null ? '' : campos[clave]).trim());
            });
            return lineas.join('\n');
        }

        function escribir() {
            fuente.value = piezas.map(function (pieza) {
                return pieza.tipo === 'ejercicio' ? formatear(pieza.campos) : pieza.raw;
            }).filter(function (trozo) {
                return String(trozo || '').trim() !== '';
            }).join('\n---\n');
        }

        function figuraPeligrosa(valor) {
            return /<\s*script\b|javascript\s*:|\bon\w+\s*=/i.test(String(valor || ''));
        }

        function avisosDe(pieza) {
            var campos = pieza.campos || {};
            var avisos = [];
            if (campos.__duplicada === '1') {
                avisos.push('hay más de un enunciado. Sepáralos con ---.');
            }
            if (!resolverTipo(campos.TIPO)) {
                avisos.push('el tipo no es válido.');
            }
            [['PREGUNTA', 'el enunciado'], ['A', 'la opción A'], ['B', 'la opción B'], ['C', 'la opción C'], ['D', 'la opción D'], ['SOLUCION', 'la solución']].forEach(function (par) {
                if (!String(campos[par[0]] || '').trim()) {
                    avisos.push('falta ' + par[1] + '.');
                }
            });
            if (!normalizarCorrecta(campos.CORRECTA)) {
                avisos.push('la respuesta correcta tiene que ser A, B, C o D.');
            }
            if (figuraPeligrosa(campos.FIGURA)) {
                avisos.push('la figura no puede incluir código ejecutable.');
            }
            if (!avisos.length && avisosServidor[String(pieza.numero)] && !editadas.has(String(pieza.numero))) {
                avisos = avisosServidor[String(pieza.numero)].slice();
            }
            return avisos;
        }

        function crearCampo(clave, etiqueta, valor, filas) {
            var grupo = el('label', 'pregunta-preview-campo');
            grupo.appendChild(el('span', 'form-label', etiqueta));
            var control = document.createElement(filas ? 'textarea' : 'input');
            control.className = 'form-control';
            control.setAttribute('data-campo', clave);
            if (filas) {
                control.rows = filas;
            } else {
                control.type = 'text';
            }
            control.value = valor || '';
            grupo.appendChild(control);
            return grupo;
        }

        function crearTipo(valor) {
            var grupo = el('label', 'pregunta-preview-campo');
            grupo.appendChild(el('span', 'form-label', 'Tipo'));
            var select = document.createElement('select');
            select.className = 'form-select';
            select.setAttribute('data-campo', 'TIPO');
            Object.keys(tipos).forEach(function (clave) {
                var opcion = document.createElement('option');
                opcion.value = clave;
                opcion.textContent = tipos[clave];
                opcion.selected = clave === valor;
                select.appendChild(opcion);
            });
            grupo.appendChild(select);
            return grupo;
        }

        function pintarAvisos(contenedor, avisos, revisada) {
            if (avisos.length) {
                var caja = el('div', 'pregunta-preview-alertas');
                caja.appendChild(el('strong', null, 'Este ejercicio no se publicará así'));
                var items = el('ul');
                avisos.forEach(function (aviso) {
                    items.appendChild(el('li', null, aviso));
                });
                caja.appendChild(items);
                contenedor.appendChild(caja);
            } else if (revisada) {
                contenedor.appendChild(el('p', 'pregunta-preview-revisada', 'Se comprobará de nuevo al publicar.'));
            }
        }

        function botonEliminar(posicion) {
            var quitar = el('button', 'pregunta-preview-boton pregunta-preview-boton-quitar', 'Eliminar');
            quitar.type = 'button';
            quitar.setAttribute('data-accion', 'eliminar');
            quitar.setAttribute('data-indice', String(posicion));
            return quitar;
        }

        function pintarEjercicio(pieza, posicion) {
            var campos = pieza.campos;
            var avisos = avisosDe(pieza);
            var card = el('article', 'pregunta-preview' + (avisos.length ? ' tiene-aviso' : '') + (editando === posicion ? ' esta-editando' : ''));
            card.setAttribute('data-numero', String(pieza.numero));
            var cabecera = el('header', 'pregunta-preview-cabecera');
            cabecera.appendChild(el('span', 'pregunta-preview-num', String(pieza.numero)));
            var identidad = el('div', 'pregunta-preview-identidad');
            identidad.appendChild(el('p', 'pregunta-preview-kicker', editando === posicion ? 'Editando el ejercicio ' + pieza.numero : 'Ejercicio ' + pieza.numero));
            if (editando !== posicion) {
                var nombre = tipos[campos.TIPO] || 'Sin tipo';
                identidad.appendChild(el('p', 'pregunta-preview-meta', nombre));
                if (avisos.length || editadas.has(String(pieza.numero))) {
                    var chips = el('div', 'pregunta-preview-chips');
                    if (editadas.has(String(pieza.numero)) && !avisos.length) {
                        chips.appendChild(el('span', 'pregunta-preview-chip es-editada', 'Editada'));
                    }
                    if (avisos.length) {
                        chips.appendChild(el('span', 'pregunta-preview-chip es-aviso', 'Por revisar'));
                    }
                    identidad.appendChild(chips);
                }
            }
            cabecera.appendChild(identidad);
            if (editando !== posicion) {
                var accionesCabecera = el('div', 'pregunta-preview-cabecera-acciones');
                var editar = el('button', 'pregunta-preview-boton', 'Editar');
                editar.type = 'button';
                editar.setAttribute('data-accion', 'editar');
                editar.setAttribute('data-indice', String(posicion));
                accionesCabecera.appendChild(editar);
                accionesCabecera.appendChild(botonEliminar(posicion));
                cabecera.appendChild(accionesCabecera);
            }
            card.appendChild(cabecera);

            if (editando === posicion) {
                var formEdicion = el('div', 'pregunta-preview-form');
                pintarAvisos(formEdicion, avisos, editadas.has(String(pieza.numero)));
                formEdicion.appendChild(crearTipo(resolverTipo(baseCampos.TIPO)));
                formEdicion.appendChild(crearCampo('PREGUNTA', 'Enunciado', baseCampos.PREGUNTA, 4));
                formEdicion.appendChild(crearCampo('FIGURA', 'Figura (SVG o HTML, opcional)', baseCampos.FIGURA, 5));
                var opciones = el('div', 'pregunta-preview-campos es-opciones');
                ['A', 'B', 'C', 'D'].forEach(function (letra) {
                    opciones.appendChild(crearCampo(letra, 'Opción ' + letra, baseCampos[letra], 2));
                });
                formEdicion.appendChild(opciones);
                var correcta = el('fieldset', 'pregunta-preview-correcta');
                correcta.appendChild(el('legend', null, 'Respuesta correcta'));
                var letras = el('div', 'pregunta-preview-letras');
                var letraActual = normalizarCorrecta(baseCampos.CORRECTA);
                ['A', 'B', 'C', 'D'].forEach(function (letra) {
                    var opcion = el('button', 'pregunta-preview-letra-opcion' + (letraActual === letra ? ' activa' : ''), letra);
                    opcion.type = 'button';
                    opcion.setAttribute('data-accion', 'correcta');
                    opcion.setAttribute('data-letra', letra);
                    letras.appendChild(opcion);
                });
                correcta.appendChild(letras);
                formEdicion.appendChild(correcta);
                formEdicion.appendChild(crearCampo('SOLUCION', 'Solución', baseCampos.SOLUCION, 3));
                var acciones = el('div', 'pregunta-preview-acciones');
                var listo = el('button', 'pregunta-preview-boton pregunta-preview-boton-principal', 'Listo');
                listo.type = 'button';
                listo.setAttribute('data-accion', 'aplicar');
                var cancelar = el('button', 'pregunta-preview-boton', 'Cancelar');
                cancelar.type = 'button';
                cancelar.setAttribute('data-accion', 'cancelar');
                acciones.appendChild(listo);
                acciones.appendChild(cancelar);
                acciones.appendChild(botonEliminar(posicion));
                formEdicion.appendChild(acciones);
                card.appendChild(formEdicion);
                return card;
            }

            var cuerpo = el('div', 'pregunta-preview-cuerpo');
            pintarAvisos(cuerpo, avisos, editadas.has(String(pieza.numero)));
            cuerpo.appendChild(el('p', 'pregunta-preview-texto' + (campos.PREGUNTA ? '' : ' es-vacio'), campos.PREGUNTA || 'Sin enunciado'));
            if (String(campos.FIGURA || '').trim() && !figuraPeligrosa(campos.FIGURA)) {
                var figura = el('div', 'psico-figura');
                figura.innerHTML = campos.FIGURA;
                cuerpo.appendChild(figura);
            }
            var opcionesVista = el('ul', 'pregunta-preview-opciones');
            var letraCorrecta = normalizarCorrecta(campos.CORRECTA);
            ['A', 'B', 'C', 'D'].forEach(function (letra) {
                var item = el('li', 'pregunta-preview-opcion' + (letra === letraCorrecta ? ' es-correcta' : ''));
                item.appendChild(el('span', 'pregunta-preview-letra', letra));
                item.appendChild(el('span', 'pregunta-preview-opcion-texto' + (campos[letra] ? '' : ' es-vacio'), campos[letra] || 'Sin texto'));
                if (letra === letraCorrecta) {
                    item.appendChild(el('span', 'pregunta-preview-marca', 'Correcta'));
                }
                opcionesVista.appendChild(item);
            });
            cuerpo.appendChild(opcionesVista);
            if (String(campos.SOLUCION || '').trim()) {
                var explica = el('div', 'pregunta-preview-explica');
                explica.appendChild(el('span', null, 'Solución'));
                explica.appendChild(el('p', null, campos.SOLUCION));
                cuerpo.appendChild(explica);
            }
            card.appendChild(cuerpo);
            return card;
        }

        function ejerciciosValidos() {
            return piezas.filter(function (pieza) {
                return pieza.tipo === 'ejercicio' && avisosDe(pieza).length === 0;
            });
        }

        function actualizarBoton() {
            if (!form) {
                return;
            }
            var boton = form.querySelector('button[name="accion"][value="publicar"]') || form.querySelector('button[type="submit"]');
            if (!boton) {
                return;
            }
            var esExamen = boton.getAttribute('name') === 'accion';
            var total = ejerciciosValidos().length;
            var pendientes = piezas.some(function (pieza) {
                return pieza.tipo === 'ejercicio' && avisosDe(pieza).length > 0;
            });
            if (total > 0 && !pendientes) {
                boton.className = 'btn btn-success';
                boton.textContent = (esExamen ? 'Publicar examen con ' : 'Publicar ') + total + (total === 1 ? ' ejercicio' : ' ejercicios');
            } else {
                boton.className = 'btn btn-primary';
                boton.textContent = 'Comprobar de nuevo';
            }
        }

        function render() {
            var ejercicios = piezas.filter(function (pieza) {
                return pieza.tipo === 'ejercicio';
            });
            indice.replaceChildren();
            lista.replaceChildren();
            if (!piezas.length) {
                fuente.hidden = false;
                fuente.classList.add('form-control');
                fuente.rows = 16;
                resumen.textContent = 'No se reconoció ningún ejercicio. Corrige el texto y vuelve a comprobar.';
                actualizarBoton();
                return;
            }
            fuente.hidden = true;
            var porRevisar = ejercicios.filter(function (pieza) {
                return avisosDe(pieza).length > 0;
            }).length;
            resumen.textContent = ejercicios.length + (ejercicios.length === 1 ? ' ejercicio' : ' ejercicios')
                + (porRevisar ? ' · ' + porRevisar + ' por revisar' : '')
                + '. La opción en verde es la correcta.';
            if (ejercicios.length > 1) {
                ejercicios.forEach(function (pieza) {
                    var boton = el('button', 'pregunta-preview-ir' + (avisosDe(pieza).length ? ' tiene-aviso' : ''), String(pieza.numero));
                    boton.type = 'button';
                    boton.setAttribute('data-accion', 'ir');
                    boton.setAttribute('data-numero', String(pieza.numero));
                    indice.appendChild(boton);
                });
            }
            piezas.forEach(function (pieza, posicion) {
                if (pieza.tipo === 'ejercicio') {
                    lista.appendChild(pintarEjercicio(pieza, posicion));
                    return;
                }
                var nota = el('article', 'pregunta-preview es-nota');
                var cabecera = el('header', 'pregunta-preview-cabecera');
                cabecera.appendChild(el('span', 'pregunta-preview-num es-nota', '…'));
                var identidad = el('div', 'pregunta-preview-identidad');
                identidad.appendChild(el('p', 'pregunta-preview-kicker', 'Texto que no se publicará'));
                cabecera.appendChild(identidad);
                var quitar = el('button', 'pregunta-preview-boton pregunta-preview-boton-quitar', 'Quitar');
                quitar.type = 'button';
                quitar.setAttribute('data-accion', 'eliminar');
                quitar.setAttribute('data-indice', String(posicion));
                cabecera.appendChild(quitar);
                nota.appendChild(cabecera);
                nota.appendChild(el('p', 'pregunta-preview-nota', pieza.raw));
                lista.appendChild(nota);
            });
            actualizarBoton();
        }

        function abrir(posicion) {
            var pieza = piezas[posicion];
            if (!pieza || pieza.tipo !== 'ejercicio') {
                return;
            }
            editando = posicion;
            baseCampos = {};
            ORDEN.forEach(function (clave) {
                baseCampos[clave] = pieza.campos[clave] || '';
            });
            render();
        }

        function leerEditor() {
            var card = lista.querySelector('.esta-editando');
            if (!card || !baseCampos) {
                return;
            }
            card.querySelectorAll('[data-campo]').forEach(function (control) {
                baseCampos[control.getAttribute('data-campo')] = control.value;
            });
            var activa = card.querySelector('[data-accion="correcta"].activa');
            if (activa) {
                baseCampos.CORRECTA = activa.getAttribute('data-letra') || '';
            }
        }

        function aplicar() {
            if (editando === null) {
                return;
            }
            leerEditor();
            piezas[editando].campos = baseCampos;
            editadas.add(String(piezas[editando].numero));
            editando = null;
            baseCampos = null;
            escribir();
            piezas = parsear(fuente.value);
            render();
        }

        root.addEventListener('click', function (evento) {
            var boton = evento.target.closest('button');
            if (!boton || !root.contains(boton)) {
                return;
            }
            var accion = boton.getAttribute('data-accion');
            if (accion === 'editar') {
                abrir(Number(boton.getAttribute('data-indice')));
            } else if (accion === 'correcta') {
                var grupo = boton.parentElement;
                if (!grupo) {
                    return;
                }
                grupo.querySelectorAll('[data-accion="correcta"]').forEach(function (otra) {
                    otra.classList.toggle('activa', otra === boton);
                });
            } else if (accion === 'aplicar') {
                aplicar();
            } else if (accion === 'cancelar') {
                editando = null;
                baseCampos = null;
                render();
            } else if (accion === 'eliminar') {
                var posicion = Number(boton.getAttribute('data-indice'));
                var pieza = piezas[posicion];
                if (!pieza) {
                    return;
                }
                var mensaje = pieza.tipo === 'ejercicio'
                    ? '¿Quitas el ejercicio ' + pieza.numero + '? No se publicará.'
                    : '¿Quitas este texto del lote?';
                if (!window.confirm(mensaje)) {
                    return;
                }
                piezas.splice(posicion, 1);
                editando = null;
                baseCampos = null;
                escribir();
                piezas = parsear(fuente.value);
                render();
            } else if (accion === 'ir') {
                var destino = lista.querySelector('[data-numero="' + boton.getAttribute('data-numero') + '"]');
                if (destino) {
                    destino.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }
        });

        if (form) {
            form.addEventListener('submit', function () {
                if (editando !== null) {
                    aplicar();
                } else {
                    escribir();
                }
            });
        }

        piezas = parsear(fuente.value);
        render();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', iniciar);
    } else {
        iniciar();
    }
    document.addEventListener('turbo:load', iniciar);
})();
