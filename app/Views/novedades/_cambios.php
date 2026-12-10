<div class="novedades-nota-contenido">
    <p class="text-body-secondary mb-3" x-show="novedadesResumenPropio(parte)"
        x-text="parte.resumen"></p>
    <ul class="novedades-cambios mb-0">
        <template x-for="(cambio, indice) in novedadesCambios(parte.detalle)" :key="indice">
            <li><i class="ti ti-check" aria-hidden="true"></i><span x-text="cambio"></span></li>
        </template>
    </ul>
</div>
