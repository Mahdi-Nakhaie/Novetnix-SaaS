import json
import re
from pathlib import Path


def r3(value):
    return round(float(value) + 0.0, 3)


def solve(data):
    raw = str(data.get('expression', ''))
    tokens = re.findall(r'\d+\.?\d*|[()+\-*/]', raw.replace(' ', ''))
    if ''.join(tokens) != raw.replace(' ', '') or not tokens:
        return {'error': 'invalid_expression'}
    position = [0]

    def peek():
        return tokens[position[0]] if position[0] < len(tokens) else None

    def take():
        position[0] += 1
        return tokens[position[0] - 1]

    def expression():
        value = term()
        while peek() in ('+', '-'):
            value = value + term() if take() == '+' else value - term()
        return value

    def term():
        value = factor()
        while peek() in ('*', '/'):
            operator = take()
            right = factor()
            if operator == '/' and right == 0:
                raise ZeroDivisionError
            value = value * right if operator == '*' else value / right
        return value

    def factor():
        token = take()
        if token == '-':
            return -factor()
        if token == '(':
            value = expression()
            if take() != ')':
                raise ValueError
            return value
        if token in ('+', ')', None):
            raise ValueError
        return float(token)

    try:
        value = expression()
    except ZeroDivisionError:
        return {'error': 'division_by_zero'}
    except (ValueError, IndexError):
        return {'error': 'invalid_expression'}
    if position[0] != len(tokens):
        return {'error': 'invalid_expression'}
    return {'value': r3(value)}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
