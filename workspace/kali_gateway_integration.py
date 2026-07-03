#!/usr/bin/env python3
"""
KALI GATEWAY INTEGRATION — Drop-in replacement for subprocess.run / file I/O
Import this instead of subprocess to make all Kali actions visible in the Dev dashboard.

Usage in any Kali script:
    from kali_gateway_integration import gw
    
    # Instead of subprocess.run("ls -la", shell=True, capture_output=True, text=True)
    result = gw.run_command("ls -la")
    
    # Instead of Path("file.py").write_text(code)
    gw.write_file("file.py", code)
    
    # Instead of Path("file.py").read_text()
    result = gw.read_file("file.py")
    
    # Log thinking/planning
    gw.think("Analyzing the network scan results...")
"""

from kali_tool_gateway import ToolGateway

# Singleton gateway instance — all scripts share this
gw = ToolGateway(source='kali-auto')


def patch_autonomous_core():
    """
    Monkey-patch KaliAutonomous.take_action to route through the gateway.
    Call this once at startup to make the autonomous core transparent.
    
    Usage:
        from kali_gateway_integration import patch_autonomous_core
        patch_autonomous_core()
    """
    try:
        from kali_autonomous_core import KaliAutonomous
        
        _original_take_action = KaliAutonomous.take_action
        
        def transparent_take_action(self, action_name, command):
            gw.think(f"Deciding: {action_name}", category='autonomous')
            result = gw.run_command(command, description=f"Autonomous: {action_name}")
            
            if result.get('status') == 'done':
                self.status['actions_taken'] += 1
                self.log(f"Action: {action_name} - OK")
                return True
            else:
                self.log(f"Action: {action_name} - FAILED")
                return False
        
        KaliAutonomous.take_action = transparent_take_action
        gw.log("✓ Autonomous core patched — all actions now visible in Dev dashboard")
        
    except ImportError:
        gw.log("⚠ Could not patch autonomous core (not found)", level='warn')


# Quick test
if __name__ == '__main__':
    print("Testing gateway integration...")
    gw.log("Gateway integration test started")
    gw.think("This is a test thought from the integration layer")
    result = gw.run_command("echo 'Hello from Kali gateway!'")
    print(f"Command result: {result['status']}")
    gw.write_file("/tmp/kali_gateway_test.txt", "# Test file\nWritten by Kali's tool gateway\n")
    gw.log("Gateway integration test complete ✓")
    print("Done! Check the Dev dashboard to see these actions.")
