"""Prueba del motor NLP en consola: muestra la intención (BETO), la confianza y las entidades.

Uso (desde Clinica/):  python prueba_bot.py
"""

from datetime import date

import api_chatbot

print("Cargando el modelo BETO...")
api_chatbot.cargar_modelo()
if api_chatbot.estado["modelo"] is None:
    raise SystemExit(api_chatbot.estado["error"])

print("¡Chatbot listo! Escribe 'salir' para terminar.\n")
print("-" * 50)

while True:
    mensaje = input("Tú (Paciente): ")
    if mensaje.lower() == "salir":
        print("Chat finalizado.")
        break

    candidatas = api_chatbot.clasificar(mensaje)
    entidades = api_chatbot.extractor.extraer(mensaje, date.today())["entidades"]

    print(f"-> Intención: {candidatas[0]['intencion']} ({candidatas[0]['confianza']:.0%})")
    print("   Otras: " + ", ".join(f"{c['intencion']} ({c['confianza']:.0%})" for c in candidatas[1:3]))
    print("   Entidades: " + (", ".join(f"{k}={v['nombre'] if isinstance(v, dict) else v}" for k, v in entidades.items() if v) or "ninguna"))
    print("-" * 50)
