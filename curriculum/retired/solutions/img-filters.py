import base64
import io
from pathlib import Path

from PIL import Image, ImageFilter


def solve(data):
    source = data.get('image')
    image = Image.open(io.BytesIO(base64.b64decode(source))) if source else Image.open(data['image_path'])
    applied = []
    result = image
    if data.get('blur'):
        result = result.filter(ImageFilter.BLUR)
        applied.append('blur')
    if data.get('sharpen'):
        result = result.filter(ImageFilter.SHARPEN).filter(ImageFilter.EDGE_ENHANCE)
        applied.append('sharpen')
    if not applied:
        return {'error': 'no_filter'}
    target = Path('outputs/images/filtered.png')
    target.parent.mkdir(parents=True, exist_ok=True)
    result.save(target)
    return {'width': result.width, 'height': result.height, 'mode': result.mode, 'applied': applied}

if __name__ == '__main__':
    import json
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
