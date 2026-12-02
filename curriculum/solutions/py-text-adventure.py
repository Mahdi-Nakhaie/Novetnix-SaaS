import copy
import json
from pathlib import Path


def solve(data):
    rooms = copy.deepcopy(data['rooms'])
    if data['start'] not in rooms:
        return {'error': 'unknown_room'}
    room, inventory, steps = data['start'], [], 0
    for command in data['commands']:
        parts = command.strip().split()
        if not parts:
            continue
        if parts[0] == 'go' and len(parts) == 2 and parts[1] in rooms[room]['exits']:
            room = rooms[room]['exits'][parts[1]]
            steps += 1
        elif parts[0] == 'take' and len(parts) == 2 and parts[1] in rooms[room]['items']:
            rooms[room]['items'].remove(parts[1])
            inventory.append(parts[1])
            steps += 1
        elif parts[0] == 'drop' and len(parts) == 2 and parts[1] in inventory:
            inventory.remove(parts[1])
            rooms[room]['items'].append(parts[1])
            steps += 1
        elif parts[0] == 'look':
            steps += 1
    return {'final_room': room, 'inventory': inventory, 'steps': steps}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
