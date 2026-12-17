from pathlib import Path
from reportlab.pdfgen.canvas import Canvas
from reportlab.lib.pagesizes import A4
from reportlab.lib.colors import HexColor
from reportlab.pdfbase import pdfmetrics as fm
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.lib.utils import simpleSplit
import re
for n,font in [('A','Arial'),('B','Arial Bold'),('M','Courier New')]:
 fm.registerFont(TTFont(n,'/System/Library/Fonts/Supplemental/'+font+'.ttf'))
doc=Path('docs/lls-backup.md').read_text().strip().split('\n\n')
pdf='output/pdf/lls-admin-recovery.pdf'
w,h=A4
c=Canvas(pdf,pagesize=A4)
c.setTitle('LLS • Восстановление CRM за три шага')
navy='#102D43'
teal='#006E68'
def label(x,y,t,z=10,f='A',color=navy):
 c.setFillColor(HexColor(color)); c.setFont(f,z); c.drawString(x,h-y,t)
 assert x+fm.stringWidth(t,f,z)<w-22,(x,t)
def box(x,y,wi,he,color,r=6):
 c.setFillColor(HexColor(color)); c.roundRect(x,h-y-he,wi,he,r,fill=1,stroke=0)
def paragraph(t,y,x=38,z=10.6,lead=13.7,f='A',color=navy):
 for line in simpleSplit(t,f,z,w-x-37):
  label(x,y,line,z,f,color)
  y+=lead
 return y
box(0,0,w,78,navy,0)
label(36,26,'LLS     /     ПАМЯТКА АДМИНИСТРАТОРА',9,'B','#92E6D8')
label(452,26,'17.12.2026    •    v2',9,'B','#DAEBF3')
label(35,59,doc[0][2:],23,'B','#FFFFFF')
y=paragraph(doc[1],99,36,10.5,13.4)
for t in doc[2:-2]:
 if t.startswith('##'):
  y+=13
  box(36,y-14,21,21,teal,5)
  label(43,y+1,t[3],11,'B','#FFFFFF')
  label(66,y+1,t[6:],14.6,'B')
  y+=21
 elif t.startswith('```'):
  lines=t.splitlines()[1:-1]
  box(36,y-9,w-72,12*len(lines)+10,'#EAF1F5')
  for l in lines:
   label(45,y+3,l,9.8,'M')
   y+=12
  y+=15
 else:
  y=paragraph(t,y)+4
print('main ends',y)
assert y<=712
heading,first,second=doc[-2].replace('<br>','').replace('`','').splitlines()
assert first.strip()==second.strip()=='_'*65
label(38,724,heading.strip().strip('*'),10.8,'B',teal)
c.saveState()
c.setLineWidth(0.75)
c.setDash(4,2.5)
c.setStrokeColor(HexColor('#607F8D'))
for pos in (725,751):
 c.line(201,h-pos,w-38,h-pos)
c.restoreState()
box(36,773,w-72,48,'#E0F4EF')
paragraph(doc[-1],792,47,10,14,'B',teal)
c.showPage();c.save()
from pypdf import PdfReader
q=PdfReader(pdf)
assert len(q.pages)==1
for t in ('RESTORE','START','02:00','03:00','/mnt/key/restore.key','docker compose version'):
 assert t in q.pages[0].extract_text(),t

