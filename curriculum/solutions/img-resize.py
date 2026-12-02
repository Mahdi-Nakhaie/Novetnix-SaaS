import base64
import io
from pathlib import Path

from PIL import Image


def solve(data):
    source = data.get('image')
    image = Image.open(io.BytesIO(base64.b64decode(source))) if source else Image.open(data['image_path'])
    width, height = data.get('width'), data.get('height')
    if not isinstance(width, int) or not isinstance(height, int) or width <= 0 or height <= 0:
        return {'error': 'invalid_size'}
    resized = image.resize((width, height), Image.LANCZOS)
    target = Path('outputs/images/resized.png')
    target.parent.mkdir(parents=True, exist_ok=True)
    resized.save(target)
    return {'width': resized.width, 'height': resized.height, 'mode': resized.mode}

if __name__ == '__main__':
    import json
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
