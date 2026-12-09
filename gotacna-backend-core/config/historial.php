<?php

return [
    'conservacion_dias' => max(1, (int) env('HISTORIAL_CONSERVACION_DIAS', 180)),
    'contacto_dias' => max(1, (int) env('HISTORIAL_CONTACTO_DIAS', 30)),
];
