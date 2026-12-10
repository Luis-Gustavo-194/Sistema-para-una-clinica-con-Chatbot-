<?php

namespace App\Http\Controllers\Recepcion;

use App\Http\Controllers\Controller;
use App\Services\PanelOperacionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

// HU14: panel del día para Recepcionista y Administrador (el acceso lo controla el middleware 'rol').
// El navegador lo recarga cada INTERVALO_SEGUNDOS pidiendo solo el fragmento "panel" (?fragmento=1).
class PanelController extends Controller
{
    const INTERVALO_SEGUNDOS = 60;

    public function index(Request $request): View|string
    {
        $vista = view('recepcion.panel', PanelOperacionService::resumenDelDia() + ['intervalo' => self::INTERVALO_SEGUNDOS]);

        return $request->boolean('fragmento') ? $vista->fragment('panel') : $vista;
    }
}
