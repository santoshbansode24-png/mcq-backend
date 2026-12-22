import React from 'react';
import { View } from 'react-native';

const SkeletonLoader = ({ width = '100%', height = 80, borderRadius = 12, style, isDarkMode = false }) => {
    const backgroundColor = isDarkMode ? '#334155' : '#e2e8f0';
    return (
        <View style={[{ width, height, borderRadius, backgroundColor, opacity: 0.7 }, style]} />
    );
};

export default React.memo(SkeletonLoader);
