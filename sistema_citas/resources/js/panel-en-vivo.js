/*
 * HU14: recarga automática del panel del día (polling, sin WebSocket).
 * Uso en Blade: <div x-data="panelEnVivo" data-url="...?fragmento=1" data-intervalo="60">
 *                   <div x-ref="contenido">@fragment('panel') ... @endfragment</div>
 *               </div>
 * Cada "intervalo" segundos pide al servidor solo el fragmento y lo reemplaza. Se pausa mientras
 * la pestaña está oculta y se detiene si la sesión expiró (el servidor redirige al login).
 */
export function panelEnVivo() {
    return {
        cargando: false,
        error: '',
        temporizador: null,

        init() {
            this.url = this.$el.dataset.url;
            this.intervalo = Number(this.$el.dataset.intervalo || 60) * 1000;
            this.alCambiarVisibilidad = () => {
                if (document.hidden) {
                    this.detener();
                } else {
                    this.actualizar();
                    this.programar();
                }
            };
            document.addEventListener('visibilitychange', this.alCambiarVisibilidad);
            this.programar();
        },

        destroy() {
            this.detener();
            document.removeEventListener('visibilitychange', this.alCambiarVisibilidad);
        },

        programar() {
            this.detener();
            this.temporizador = setInterval(() => this.actualizar(), this.intervalo);
        },

        detener() {
            clearInterval(this.temporizador);
            this.temporizador = null;
        },

        async actualizar() {
            if (this.cargando) return;
            this.cargando = true;

            try {
                const respuesta = await fetch(this.url, {
                    headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                });

                if (respuesta.redirected) {
                    this.detener();
                    this.error = 'Tu sesión expiró. Vuelve a iniciar sesión para seguir viendo el panel.';
                } else if (!respuesta.ok) {
                    this.error = 'No se pudo actualizar el panel. Se volverá a intentar en un momento.';
                } else {
                    this.$refs.contenido.innerHTML = await respuesta.text();
                    this.error = '';
                }
            } catch {
                this.error = 'Sin conexión con el servidor. Se volverá a intentar en un momento.';
            } finally {
                this.cargando = false;
            }
        },
    };
}
