<div class="modal fade" id="sistemasNovedadEditor" x-ref="modal" tabindex="-1" aria-labelledby="sistemasNovedadTitulo" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" @submit.prevent="guardar()" novalidate>
            <div class="modal-header modal-colored-header bg-primary text-white">
                <h2 class="modal-title fs-5 text-white" id="sistemasNovedadTitulo">
                    <i class="ti ti-speakerphone me-1" aria-hidden="true"></i>
                    <span x-text="indice === null ? 'Nuevo cambio de un módulo' : 'Editar sección'"></span>
                </h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="ocupado"></button>
            </div>
            <div class="modal-body" :aria-busy="ocupado">
                <p class="visually-hidden" role="alert" x-text="errorEditor"></p>
                <template x-if="seccion">
                    <fieldset :disabled="ocupado">
                        <div class="mb-3 select2-modal-field" x-ref="moduloWrapper" :class="{ 'is-invalid': campoInvalido === 'modulo' }">
                            <label class="form-label" for="novedadModulo">Módulo:</label>
                            <select class="form-select" id="novedadModulo" x-ref="modulo" x-model="seccion.modulo_id" :disabled="!!vista?.publicado_en"
                                :class="{ 'is-invalid': campoInvalido === 'modulo' }" :aria-invalid="campoInvalido === 'modulo'"
                                @change="campoInvalido = ''" required>
                                <option value="">Selecciona un módulo</option>
                                <template x-for="[grupo, opciones] in Object.entries(gruposModulos)" :key="grupo">
                                    <optgroup :label="grupo">
                                        <template x-for="[id, nombre] in Object.entries(opciones)" :key="id">
                                            <option :value="id" :disabled="moduloOcupado(id)" :selected="seccion.modulo_id === id" x-text="nombre"></option>
                                        </template>
                                    </optgroup>
                                </template>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="novedadCambios">Cambios y correcciones:</label>
                            <textarea class="form-control" id="novedadCambios" x-ref="detalle" x-model="seccion.detalle" rows="6"
                                maxlength="12000" aria-describedby="novedadCambiosAyuda" autocomplete="off"
                                :class="{ 'is-invalid': campoInvalido === 'detalle' }" :aria-invalid="campoInvalido === 'detalle'"
                                @input="campoInvalido = ''" placeholder="Ej. Se corrigió el filtro de fechas del reporte." required></textarea>
                            <div id="novedadCambiosAyuda" class="form-text">Escribe un cambio por renglón. Portal3 genera el título y el resumen.</div>
                        </div>
                    </fieldset>
                </template>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="ocupado">
                    <i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar
                </button>
                <button type="submit" class="btn btn-success" :disabled="ocupado">
                    <span class="spinner-border spinner-border-sm me-1" x-show="ocupado" aria-hidden="true"></span>
                    <i class="ti ti-check me-1" x-show="!ocupado" aria-hidden="true"></i>Guardar
                </button>
            </div>
        </form>
    </div>
</div>
