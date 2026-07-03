import { useState, useEffect, useCallback } from 'react';
import { io, Socket } from 'socket.io-client';

export const useWebSocket = () => {
  const [socket, setSocket] = useState<Socket | null>(null);
  const [connected, setConnected] = useState(false);
  const [messages, setMessages] = useState<any[]>([]);

  const connectWebSocket = useCallback(() => {
    const newSocket = io('http://localhost:8000', {
      transports: ['websocket'],
    });

    newSocket.on('connect', () => {
      console.log('WebSocket connected');
      setConnected(true);
      setSocket(newSocket);
    });

    newSocket.on('disconnect', () => {
      console.log('WebSocket disconnected');
      setConnected(false);
    });

    newSocket.on('update', (data) => {
      setMessages(prev => [...prev.slice(-99), data]);
      console.log('WebSocket update received:', data);
    });

    newSocket.on('message', (data) => {
      console.log('WebSocket message received:', data);
    });

    return newSocket;
  }, []);

  const sendMessage = useCallback((message: any) => {
    if (socket && connected) {
      socket.emit('message', message);
    }
  }, [socket, connected]);

  useEffect(() => {
    const ws = connectWebSocket();
    
    return () => {
      if (ws) {
        ws.disconnect();
      }
    };
  }, [connectWebSocket]);

  return {
    socket,
    connected,
    messages,
    connectWebSocket,
    sendMessage,
  };
};