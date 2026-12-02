import base64
import io
from pathlib import Path

from PIL import Image


def solve(data):
    source = data.get('image')
    if not source:
        return {'error': 'invalid_image'}
    try:
        image = Image.open(io.BytesIO(base64.b64decode(source)))
    except Exception:
        return {'error': 'invalid_image'}
    gray = image.convert('L')
    values = list(gray.getdata())
    target = Path('outputs/images/grayscale.png')
    target.parent.mkdir(parents=True, exist_ok=True)
    gray.save(target)
    return {'width': gray.width, 'height': gray.height, 'mode': gray.mode,
            'mean': round(sum(values) / len(values))}

if __name__ == '__main__':
    import json
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
