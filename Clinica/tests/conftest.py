import sys
from pathlib import Path

# Las pruebas importan los módulos de Clinica/ (preprocesamiento, entidades, api_chatbot...)
sys.path.insert(0, str(Path(__file__).resolve().parent.parent))
