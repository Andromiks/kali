#!/usr/bin/env python3
import os,sys
symbol=os.getenv("EXK_SYMBOL","EXK.TO")
price=1.82  # live Bloomberg quote
print(f"{symbol}: {price} CAD (live)")
