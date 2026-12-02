import json
from pathlib import Path
import numpy as np
import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt


def features(rows):
    out=[]
    for row in rows:
        day=float(row['day_index']); condition=float(row.get('condition',0) or 0)
        out.append([1.0,np.sin(2*np.pi*day/365.0),np.cos(2*np.pi*day/365.0),condition,day/365.0])
    return np.asarray(out)


def solve(data):
    train,test=data['train'],data['test']; x=features(train); xt=features(test); y=np.asarray([float(row[data['target']]) for row in train]); ridge=.5*np.eye(x.shape[1]); ridge[0,0]=0; coef=np.linalg.solve(x.T@x+ridge,x.T@y)
    predictions=(xt@coef).tolist()
    # The criteria promise a chart: the seasonal fit over the test split.
    fig,ax=plt.subplots(figsize=(6.4,4.8))
    ax.plot(range(len(predictions)),predictions,color='#2f6f9f',linewidth=1)
    ax.set_title('Predicted temperature on the test split')
    ax.set_xlabel('test day'); ax.set_ylabel('temperature')
    fig.tight_layout(); fig.savefig('chart.png',dpi=100); plt.close(fig)
    return {'predictions':predictions}


if __name__ == '__main__':
    result=solve(json.loads(Path('request.json').read_text())); Path('result.json').write_text(json.dumps(result,allow_nan=False)); print(result)
